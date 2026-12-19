<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Tests\Integration\Database;

use Nowo\DnsKitBundle\Domain\Dto\SnapshotWarning;
use Nowo\DnsKitBundle\Domain\Dto\ZoneSnapshotView;
use Nowo\DnsKitBundle\Domain\Enum\ConnectionStatus;
use Nowo\DnsKitBundle\Domain\Enum\EnrichmentGap;
use Nowo\DnsKitBundle\Domain\Enum\RefreshOutcome;
use Nowo\DnsKitBundle\Domain\Enum\RefreshStatus;
use Nowo\DnsKitBundle\Domain\Enum\SslMode;
use Nowo\DnsKitBundle\Domain\Event\DnsSnapshotRefreshed;
use Nowo\DnsKitBundle\Domain\Exception\DnsProviderResponseException;
use Nowo\DnsKitBundle\Domain\Value\ConnectionId;
use Nowo\DnsKitBundle\Domain\Value\DnsApiToken;
use Nowo\DnsKitBundle\Domain\Value\TenantRef;
use Nowo\DnsKitBundle\Tests\Support\CloudflareFixtures;
use Nowo\DnsKitBundle\Tests\Support\Harness;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Response\MockResponse;

use function array_filter;
use function array_map;
use function array_values;
use function json_encode;

/**
 * The refresh of a user token scoped to every zone of every account whose `GET accounts` lists nothing (0.3.1, the
 * DNS_009 seen on a first real account): realistic Cloudflare v4 answers (fixtures), 0 accounts and N zones, records
 * of every type, a malformed zone and malformed records, registrar refused, a per-setting error. The run succeeds and
 * keeps its warnings with each zone, in the report and in the event; a broken envelope still fails, with the
 * exception class and a static reason in the state detail and the log line.
 */
final class CloudflareRealShapesRefreshTest extends TestCase
{
    private Harness $h;

    private ConnectionId $conn;

    protected function setUp(): void
    {
        $this->h = Harness::withSnapshot();
        $this->h->api->queue(
            CloudflareFixtures::response('user-token-verify'),
            CloudflareFixtures::response('accounts-empty'),
            CloudflareFixtures::response('zones-page-1'),
            CloudflareFixtures::response('zones-page-1'),
            CloudflareFixtures::response('dns-records-empty'),
            CloudflareFixtures::response('zone-setting-ssl'),
            CloudflareFixtures::response('registrar-403', 403),
        );
        $this->conn = new ConnectionId($this->h->connect('acme', 'Main', new DnsApiToken('fixture_user_token_0123456789abc')));
    }

    protected function tearDown(): void
    {
        $this->h->connection->close();
    }

    #[Test]
    public function aUserTokenWithNoListedAccountRefreshesWithWarnings(): void
    {
        $connection = $this->h->connections->list(Harness::ctx())[0];
        self::assertSame([ConnectionStatus::Active, []], [$connection->status, $connection->accounts], 'no account listed');

        $this->queueRun();
        $report = $this->h->refresher->refreshNow(Harness::system(), $this->conn);
        self::assertSame([RefreshOutcome::Refreshed, null], [$report->outcome, $report->errorCode]);
        self::assertSame([3, 12], [$report->zoneCount, $report->recordCount], '3 zones (one malformed skipped), 8 + 4 + 0 records');

        $codes = [];
        foreach ($report->warnings as $warning) {
            $codes[$warning->code] = ($codes[$warning->code] ?? 0) + $warning->count;
        }
        self::assertSame([SnapshotWarning::ZONE_MALFORMED => 1, SnapshotWarning::SECTION_UNAVAILABLE => 2, SnapshotWarning::RECORD_TYPE_UNSUPPORTED => 14, SnapshotWarning::RECORD_MALFORMED => 3], $codes);
        $event = $this->h->events->ofClass(DnsSnapshotRefreshed::class)[0] ?? null;
        self::assertInstanceOf(DnsSnapshotRefreshed::class, $event);
        self::assertEquals($report->warnings, $event->warnings);

        $zones = $this->h->reader->zones(Harness::ctx())->items;
        self::assertSame(['example.com', 'example.net', 'example.org'], array_map(static fn (object $z): string => $z instanceof ZoneSnapshotView ? $z->name->value : '', $zones));
        [$a, $b, $c] = $zones;
        self::assertInstanceOf(ZoneSnapshotView::class, $a);
        self::assertInstanceOf(ZoneSnapshotView::class, $b);
        self::assertInstanceOf(ZoneSnapshotView::class, $c);
        self::assertSame([SslMode::Strict, EnrichmentGap::ScopeMissing, 8], [$a->sslMode, $a->gaps['registrar_expires_on'] ?? null, $a->recordCount]);
        self::assertCount(18, $a->warnings, 'one section, 14 types, 3 malformed, merged by key');
        self::assertContains(['record_type_unsupported', 1, 'OPENPGPKEY', null, null], array_map(static fn (SnapshotWarning $w): array => [$w->code, $w->count, $w->recordType, $w->section, $w->reason], $a->warnings));
        self::assertSame([null, EnrichmentGap::NotAvailable, EnrichmentGap::ScopeMissing, 4], [$b->sslMode, $b->gaps['ssl_mode'] ?? null, $b->gaps['registrar_expires_on'] ?? null, $b->recordCount]);
        self::assertSame(['2027-01-15', [], [], 0], [$c->registrarExpiresOn?->format('Y-m-d'), $c->gaps, $c->warnings, $c->recordCount]);

        $state = $this->h->snapshot->state(new TenantRef('acme'), $this->conn);
        self::assertSame([RefreshStatus::Ok, 3, 12], [$state?->status, $state?->zoneCount, $state?->recordCount]);
        $logged = array_values(array_filter($this->h->logger->records, static fn (array $r): bool => $r['message'] === 'DNS kit refresh skipped provider objects.'));
        self::assertCount(1, $logged);
        self::assertSame('warning', $logged[0]['level']);
        self::assertStringNotContainsString('198.51.100', (string) json_encode($logged[0]['context']), 'no record content in the log');

        // The same answers again: nothing changes (the warnings are stable).
        $this->queueRun();
        $again = $this->h->refresher->refreshNow(Harness::system(), $this->conn);
        self::assertSame([0, 0, 0], [$again->added, $again->changed, $again->removed]);
    }

    #[Test]
    public function aBrokenEnvelopeStillFailsWithItsClassAndReason(): void
    {
        $this->h->api->queue(
            CloudflareFixtures::response('zones-page-1'),
            CloudflareFixtures::response('zones-page-2'),
            CloudflareFixtures::response('zone-setting-ssl'),
            CloudflareFixtures::response('registrar-403', 403),
            new MockResponse('<html>not json</html>', ['http_code' => 200]),
        );
        $report = $this->h->refresher->refreshNow(Harness::system(), $this->conn);
        self::assertSame([RefreshOutcome::Failed, 'DNS_009'], [$report->outcome, $report->errorCode]);
        $state = $this->h->snapshot->state(new TenantRef('acme'), $this->conn);
        self::assertSame(['records', 200, DnsProviderResponseException::ENVELOPE_INVALID, DnsProviderResponseException::class], [$state?->lastErrorDetail['phase'] ?? null, $state?->lastErrorDetail['http_status'] ?? null, $state?->lastErrorDetail['reason'] ?? null, $state?->lastErrorDetail['exception_class'] ?? null]);
        $logged = array_values(array_filter($this->h->logger->records, static fn (array $r): bool => $r['message'] === 'DNS kit refresh failed.'));
        self::assertSame([DnsProviderResponseException::class, DnsProviderResponseException::ENVELOPE_INVALID, 'The DNS provider sent an unexpected answer.'], [$logged[0]['context']['exception_class'] ?? null, $logged[0]['context']['reason'] ?? null, $logged[0]['context']['message'] ?? null]);
    }

    #[Test]
    public function aChangeOnlyInSkippedCountsLeavesTheZoneUnchanged(): void
    {
        $this->queueRun();
        $this->h->refresher->refreshNow(Harness::system(), $this->conn);
        $before = $this->zone('example.com');
        self::assertCount(18, $before->warnings);

        // ZMY-I3 (0.3.2): example.com lists no record now, so only its warnings (inside `gaps`) differ.
        $this->queueRun('dns-records-empty');
        $again = $this->h->refresher->refreshNow(Harness::system(), $this->conn);
        self::assertSame([RefreshOutcome::Refreshed, 0, 0], [$again->outcome, $again->added, $again->changed]);
        $after = $this->zone('example.com');
        self::assertSame($before->version, $after->version, 'no version bump for warnings only');
        self::assertSame([[SnapshotWarning::SECTION_UNAVAILABLE], $before->gaps], [array_map(static fn (SnapshotWarning $w): string => $w->code, $after->warnings), $after->gaps], 'the warnings are still current');
    }

    /**
     * The snapshot view of one zone by name.
     */
    private function zone(string $name): ZoneSnapshotView
    {
        foreach ($this->h->reader->zones(Harness::ctx())->items as $zone) {
            if ($zone instanceof ZoneSnapshotView && $zone->name->value === $name) {
                return $zone;
            }
        }
        self::fail('zone ' . $name . ' not in the snapshot');
    }

    /**
     * The answers of one run, in call order; `$records` is the record listing of example.com.
     */
    private function queueRun(string $records = 'dns-records-all-types'): void
    {
        $this->h->api->queue(
            CloudflareFixtures::response('zones-page-1'),
            CloudflareFixtures::response('zones-page-2'),
            // example.com: SSL strict, registrar refused (403), every record type.
            CloudflareFixtures::response('zone-setting-ssl'),
            CloudflareFixtures::response('registrar-403', 403),
            CloudflareFixtures::response($records),
            // example.net: per-setting error, registrar refused with an authentication code, two record pages.
            CloudflareFixtures::response('zone-setting-error', 400),
            CloudflareFixtures::response('registrar-9109', 400),
            CloudflareFixtures::response('dns-records-page-1'),
            CloudflareFixtures::response('dns-records-page-2'),
            // example.org: registered at Cloudflare, no record.
            CloudflareFixtures::response('zone-setting-ssl'),
            CloudflareFixtures::response('registrar-registration'),
            CloudflareFixtures::response('dns-records-empty'),
        );
    }
}
