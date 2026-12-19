<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Tests\Integration\Database;

use Nowo\DnsKitBundle\Domain\Dto\PageRequest;
use Nowo\DnsKitBundle\Domain\Dto\RecordFilter;
use Nowo\DnsKitBundle\Domain\Dto\RecordSnapshotView;
use Nowo\DnsKitBundle\Domain\Dto\RefreshReport;
use Nowo\DnsKitBundle\Domain\Dto\RefreshStateView;
use Nowo\DnsKitBundle\Domain\Dto\ZoneFilter;
use Nowo\DnsKitBundle\Domain\Enum\ConnectionStatus;
use Nowo\DnsKitBundle\Domain\Enum\RefreshOutcome;
use Nowo\DnsKitBundle\Domain\Enum\RefreshReason;
use Nowo\DnsKitBundle\Domain\Enum\RefreshStatus;
use Nowo\DnsKitBundle\Domain\Enum\SslMode;
use Nowo\DnsKitBundle\Domain\Event\DnsSnapshotRefreshed;
use Nowo\DnsKitBundle\Domain\Event\DnsSnapshotRefreshFailed;
use Nowo\DnsKitBundle\Domain\Exception\DnsAccessDeniedException;
use Nowo\DnsKitBundle\Domain\Exception\DnsNotFoundException;
use Nowo\DnsKitBundle\Domain\Settings\DnsKitSettings;
use Nowo\DnsKitBundle\Domain\Value\ConnectionId;
use Nowo\DnsKitBundle\Domain\Value\ProviderRecordId;
use Nowo\DnsKitBundle\Domain\Value\TenantRef;
use Nowo\DnsKitBundle\Infrastructure\Dbal\TableNames;
use Nowo\DnsKitBundle\Testing\FakeCloudflareApi;
use Nowo\DnsKitBundle\Tests\Support\Harness;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpClient\Response\MockResponse;

use function array_filter;
use function array_keys;
use function array_map;
use function array_values;
use function count;
use function json_encode;

/**
 * The leased, chunked, fetch-first refresh (contract section 9.2): snapshot content, sweep and tombstones, failures
 * keeping the snapshot, lease contention and loss, a local write during a run, pacing, debounce and follow-ups.
 */
final class SnapshotRefreshTest extends TestCase
{
    private Harness $h;

    private ConnectionId $conn;

    private string $zone1;

    private string $zone2;

    private string $www;

    protected function setUp(): void
    {
        $this->h     = Harness::withSnapshot();
        $this->conn  = new ConnectionId($this->h->connect());
        $this->zone1 = $this->h->api->addZone(Harness::ACC1, 'example.com');
        $this->zone2 = $this->h->api->addZone(Harness::ACC1, 'example.org', 'pending');
        $this->www   = $this->h->api->addRecord($this->zone1, ['type' => 'A', 'name' => 'www.example.com', 'content' => '192.0.2.10', 'proxied' => true]);
        $this->h->api->addRecord($this->zone1, ['type' => 'MX', 'name' => 'example.com', 'content' => 'mail.example.com', 'priority' => 10, 'ttl' => 3600]);
        $this->h->api->addRecord($this->zone1, ['type' => 'TXT', 'name' => 'example.com', 'content' => 'v=spf1 -all', 'ttl' => 300, 'comment' => 'spf']);
    }

    protected function tearDown(): void
    {
        $this->h->connection->close();
    }

    #[Test]
    public function aRunStoresZonesRecordsAndEnrichmentsPaced(): void
    {
        $report = $this->h->refresher->refreshNow(Harness::ctx(), $this->conn);
        self::assertSame(RefreshOutcome::Refreshed, $report->outcome);
        self::assertSame([2, 3, 5, 0, 0], [$report->zoneCount, $report->recordCount, $report->added, $report->changed, $report->removed]);
        self::assertGreaterThan(0, $report->durationMs);
        self::assertNotEmpty($this->h->sleeper->waits, 'paced at 3 calls per second');

        $zones = $this->h->reader->zones(Harness::ctx());
        self::assertSame(2, $zones->total);
        self::assertSame(['example.com', 'example.org'], array_map(static fn (\Nowo\DnsKitBundle\Domain\Dto\ZoneSnapshotView|RecordSnapshotView $z): string => $z->name->value, $zones->items));
        $zone = $zones->items[0];
        self::assertSame([SslMode::Full, '2027-01-02', 3, 1, false], [$zone->sslMode, $zone->registrarExpiresOn?->format('Y-m-d'), $zone->recordCount, $zone->version, $zone->isDeleted()]);
        self::assertSame(['ada.ns.cloudflare.com', 'bob.ns.cloudflare.com'], $zone->nameServers);
        $records = $this->h->reader->records(Harness::ctx(), $zone->id);
        self::assertSame(['MX', 'TXT', 'A'], array_map(static fn (\Nowo\DnsKitBundle\Domain\Dto\ZoneSnapshotView|RecordSnapshotView $r): string => $r->type->value, $records->items), 'by name, then type');
        self::assertSame([true, 10, 'spf'], [$records->items[2]->proxied, $records->items[0]->priority, $records->items[1]->comment]);

        $state = $this->h->snapshot->state(new TenantRef('acme'), $this->conn);
        self::assertInstanceOf(RefreshStateView::class, $state);
        self::assertSame([RefreshStatus::Ok, 1, 2, 3, null], [$state->status, $state->generation, $state->zoneCount, $state->recordCount, $state->leaseUntil]);
        $events = $this->h->events->ofClass(DnsSnapshotRefreshed::class);
        self::assertCount(1, $events);
        self::assertSame(['dns.connection.added'], $this->h->audit->keys(), 'a good run is no audit entry');

        $again = $this->h->refresher->refreshNow(Harness::system(), $this->conn);
        self::assertSame([0, 0, 0], [$again->added, $again->changed, $again->removed], 'an unchanged provider changes nothing');
        self::assertSame(1, $this->h->reader->zones(Harness::ctx())->items[0]->version);
    }

    #[Test]
    public function aTxtRecordHoldingNestedJsonComparesEqualOnTheNextRun(): void
    {
        $this->h->api->addRecord($this->zone1, ['type' => 'TXT', 'name' => 'json.example.com', 'content' => '{"b":{"d":1,"c":2},"a":[1]}']);
        self::assertSame(6, $this->h->refresher->refreshNow(Harness::ctx(), $this->conn)->added);
        $again = $this->h->refresher->refreshNow(Harness::system(), $this->conn);
        self::assertSame([0, 0, 0], [$again->added, $again->changed, $again->removed]);
    }

    #[Test]
    public function aRunSweepsRecordsAndTombstonesZonesThatAreGone(): void
    {
        $this->h->refresher->refreshNow(Harness::ctx(), $this->conn);
        $this->h->api->changeRecord($this->zone1, $this->www, ['content' => '192.0.2.20']);
        $records = $this->h->api->records($this->zone1);
        $this->h->api->removeRecord($this->zone1, array_keys($records)[2]);
        $this->h->api->removeZone($this->zone2);
        $this->h->api->addRecord($this->zone1, ['type' => 'AAAA', 'name' => 'www.example.com', 'content' => '2001:db8::1']);

        $report = $this->h->refresher->refreshNow(Harness::ctx(), $this->conn);
        self::assertSame([1, 3, 1, 1, 2], [$report->zoneCount, $report->recordCount, $report->added, $report->changed, $report->removed]);
        $live = $this->h->reader->zones(Harness::ctx());
        self::assertSame(1, $live->total);
        $all = $this->h->reader->zones(Harness::ctx(), new ZoneFilter(includeDeleted: true));
        self::assertSame(2, $all->total);
        self::assertTrue($all->items[1]->isDeleted());
        $www = $this->h->reader->records(Harness::ctx(), $live->items[0]->id, new RecordFilter(search: '192.0.2'));
        self::assertSame(['192.0.2.20', 2], [$www->items[0]->content, $www->items[0]->version]);

        // A tombstone the provider lists again comes back.
        $this->h->connection->executeStatement('UPDATE ' . (new TableNames())->zoneSnapshot() . ' SET deleted_at = ? WHERE name = ?', ['2026-11-01 00:00:00', 'example.com']);
        $back = $this->h->refresher->refreshNow(Harness::ctx(), $this->conn);
        self::assertSame(1, $back->changed);
        self::assertFalse($this->h->reader->zones(Harness::ctx())->items[0]->isDeleted());
    }

    #[Test]
    public function aFailedRunKeepsTheSnapshotAndRecordsTheError(): void
    {
        $this->h->refresher->refreshNow(Harness::ctx(), $this->conn);
        $this->h->api->queue(FakeCloudflareApi::error(500, 1000));
        $report = $this->h->refresher->refreshNow(Harness::ctx(), $this->conn);
        self::assertSame([RefreshOutcome::Failed, 'DNS_008'], [$report->outcome, $report->errorCode]);
        self::assertSame(2, $this->h->reader->zones(Harness::ctx())->total, 'the snapshot is kept');
        $state = $this->h->snapshot->state(new TenantRef('acme'), $this->conn);
        self::assertSame([RefreshStatus::Failed, 'DNS_008', 'zones', 500], [$state?->status, $state?->lastErrorCode, $state?->lastErrorDetail['phase'] ?? null, $state?->lastErrorDetail['http_status'] ?? null]);
        self::assertNotNull($state?->lastSuccessAt);
        $failed = $this->h->events->ofClass(DnsSnapshotRefreshFailed::class);
        self::assertCount(1, $failed);
        self::assertTrue($failed[0]->transient);
        self::assertSame(['dns.connection.added', 'dns.snapshot.refresh_failed'], $this->h->audit->keys());

        // Enrichments that cannot be read are gaps; a records page that fails fails the run (phase records), and the
        // zone is neither applied nor swept.
        $this->h->api->removeRecord($this->zone1, $this->www);
        $this->h->api->queue($this->okZones($this->h->api), FakeCloudflareApi::error(400, 1004), FakeCloudflareApi::error(400, 1004), FakeCloudflareApi::error(500, 1000));
        $records = $this->h->refresher->refreshNow(Harness::ctx(), $this->conn);
        self::assertSame('failed', $records->outcome->value);
        self::assertSame('records', $this->h->snapshot->state(new TenantRef('acme'), $this->conn)?->lastErrorDetail['phase']);
        self::assertSame(3, $this->h->reader->zones(Harness::ctx())->items[0]->recordCount);
    }

    #[Test]
    public function aRefusedTokenMarksTheConnectionInvalidAndLaterRunsSkipIt(): void
    {
        $this->h->api->queue(FakeCloudflareApi::error(401, 10000));
        $report = $this->h->refresher->refreshNow(Harness::ctx(), $this->conn);
        self::assertSame('DNS_004', $report->errorCode);
        self::assertSame(ConnectionStatus::Invalid, $this->h->store->find(new TenantRef('acme'), $this->conn)?->status);
        self::assertSame([RefreshOutcome::Skipped, RefreshReport::SKIP_CONNECTION], [$this->h->refresher->refreshNow(Harness::ctx(), $this->conn)->outcome, $this->h->refresher->refreshNow(Harness::ctx(), $this->conn)->skipReason]);
    }

    #[Test]
    public function capsAndRateLimitsFailTheRun(): void
    {
        $this->h->settings->settings = new DnsKitSettings(maxZonesPerConnection: 1);
        self::assertSame('DNS_012', $this->h->refresher->refreshNow(Harness::ctx(), $this->conn)->errorCode);
        $this->h->settings->settings = new DnsKitSettings(maxRecordsPerZone: 2);
        self::assertSame('DNS_012', $this->h->refresher->refreshNow(Harness::ctx(), $this->conn)->errorCode);
        $this->h->settings->settings = new DnsKitSettings();
        $this->h->api->queue(new MockResponse('{"success":false,"errors":[{"code":10013}],"messages":[],"result":null}', ['http_code' => 429, 'response_headers' => ['retry-after: 30']]));
        $report = $this->h->refresher->refreshNow(Harness::ctx(), $this->conn);
        self::assertSame('DNS_006', $report->errorCode);
        self::assertSame(0, $this->h->reader->zones(Harness::ctx())->total, 'nothing applied before the failure');
    }

    #[Test]
    public function aHeldLeaseSkipsTheRunAndAnExpiredOneIsTakenOver(): void
    {
        $tenant = new TenantRef('acme');
        $now    = $this->h->clock->now();
        $this->h->runner->write(function () use ($tenant, $now): void {
            $this->h->snapshot->ensureState($tenant, $this->conn);
            self::assertSame(1, $this->h->snapshot->lease($tenant, $this->conn, 'other-run', $now, $now->modify('+300 seconds')));
        });
        $report = $this->h->refresher->refreshNow(Harness::ctx(), $this->conn);
        self::assertSame([RefreshOutcome::Skipped, RefreshReport::SKIP_RUNNING], [$report->outcome, $report->skipReason]);
        self::assertTrue($this->h->snapshot->state($tenant, $this->conn)?->isRunning($this->h->clock->now()));

        $this->h->clock->sleep(301);
        self::assertSame(RefreshOutcome::Refreshed, $this->h->refresher->refreshNow(Harness::ctx(), $this->conn)->outcome);
        self::assertFalse($this->h->snapshot->finishRun($tenant, $this->conn, 'other-run', $now, 0, 0), 'the old holder cannot finish');
        self::assertFalse($this->h->snapshot->extendLease($tenant, $this->conn, 'other-run', $now));

        $this->h->runner->failNext(1);
        self::assertSame(RefreshReport::SKIP_RUNNING, $this->h->refresher->refreshNow(Harness::ctx(), $this->conn)->skipReason, 'a lock conflict on the lease is a skip');
    }

    #[Test]
    public function aRunThatLosesItsLeaseStopsWriting(): void
    {
        $this->h->sleeper->onSleep = function (int $wait): void {
            if ($wait === 1) {
                $this->h->connection->executeStatement('UPDATE ' . (new TableNames())->refreshState() . ' SET lease_holder = ?', ['thief']);
            }
        };
        $report = $this->h->refresher->refreshNow(Harness::ctx(), $this->conn);
        self::assertSame([RefreshOutcome::Skipped, RefreshReport::SKIP_RUNNING], [$report->outcome, $report->skipReason]);
        self::assertSame(0, $this->h->reader->zones(Harness::ctx())->total);
        self::assertTrue($this->h->logger->has('DNS kit refresh lost its lease to another run.'));
    }

    #[Test]
    public function theLeaseIsExtendedOnLongRunsAndALostExtensionStopsTheRun(): void
    {
        for ($i = 0; $i < 30; ++$i) {
            $this->h->api->addZone(Harness::ACC1, 'zone' . $i . '.example');
        }
        self::assertSame(RefreshOutcome::Refreshed, $this->h->refresher->refreshNow(Harness::ctx(), $this->conn)->outcome);
        self::assertSame(32, $this->h->reader->zones(Harness::ctx())->total);

        $this->h->sleeper->waits   = [];
        $this->h->sleeper->onSleep = function (int $wait): void {
            if ($wait === 45) {
                $this->h->connection->executeStatement('UPDATE ' . (new TableNames())->refreshState() . ' SET lease_holder = ?', ['thief']);
            }
        };
        self::assertSame(RefreshReport::SKIP_RUNNING, $this->h->refresher->refreshNow(Harness::ctx(), $this->conn)->skipReason);

        // Taken right before the call that extends the lease (the 50th): the extension fails and the run stops.
        $this->h->clock->sleep(400);
        $this->h->sleeper->waits   = [];
        $this->h->sleeper->onSleep = function (int $wait): void {
            if ($wait === 33) {
                $this->h->connection->executeStatement('UPDATE ' . (new TableNames())->refreshState() . ' SET lease_holder = ?', ['thief']);
            }
        };
        self::assertSame(RefreshReport::SKIP_RUNNING, $this->h->refresher->refreshNow(Harness::ctx(), $this->conn)->skipReason);
    }

    #[Test]
    public function aLocalWriteDuringARunIsNotReverted(): void
    {
        $this->h->refresher->refreshNow(Harness::ctx(), $this->conn);
        $zone = $this->h->reader->zones(Harness::ctx())->items[0];
        $this->h->api->removeRecord($this->zone1, $this->www);
        $this->h->sleeper->waits   = [];
        $this->h->sleeper->onSleep = function (int $wait) use ($zone): void {
            if ($wait === 1) {
                // A record write lands after the fetch began: the run leaves the zone alone.
                $this->h->runner->write(fn () => $this->h->snapshot->removeRecord(new TenantRef('acme'), $this->conn, $zone->providerZoneId, new ProviderRecordId('nothing'), $this->h->clock->now()));
            }
        };
        $report = $this->h->refresher->refreshNow(Harness::ctx(), $this->conn);
        self::assertSame(RefreshOutcome::Refreshed, $report->outcome);
        self::assertSame(3, $this->h->reader->records(Harness::ctx(), $zone->id)->total, 'the zone written during the run is not swept');
        $this->h->sleeper->onSleep = null;
        $this->h->clock->sleep(5);
        $this->h->refresher->refreshNow(Harness::ctx(), $this->conn);
        self::assertSame(2, $this->h->reader->records(Harness::ctx(), $zone->id)->total, 'the next run settles it');
    }

    #[Test]
    public function requestsAreDebouncedAndARequestDuringARunIsSentAgainAtItsEnd(): void
    {
        self::assertTrue($this->h->refresher->request(Harness::ctx(), $this->conn));
        self::assertFalse($this->h->refresher->request(Harness::ctx(), $this->conn), 'debounced');
        $this->h->clock->sleep(21);
        self::assertTrue($this->h->refresher->request(Harness::ctx(), $this->conn));
        self::assertSame([['acme', $this->conn->value, 'manual'], ['acme', $this->conn->value, 'manual']], $this->h->queue->sent);
        self::assertCount(1, $this->h->snapshot->targets(true, null, 10));

        $this->h->queue->sent      = [];
        $this->h->sleeper->onSleep = function (int $wait): void {
            if ($wait === 1) {
                self::assertFalse($this->h->refresher->request(Harness::ctx(), $this->conn), 'the running run sends it again at its end');
            }
        };
        $this->h->refresher->refreshNow(Harness::ctx(), $this->conn, RefreshReason::Manual);
        self::assertSame([['acme', $this->conn->value, 'follow_up']], $this->h->queue->sent);

        // A request made during a run that then loses its lease (or fails) is sent again too (ZFY-F7).
        $this->h->queue->sent      = [];
        $this->h->sleeper->waits   = [];
        $this->h->sleeper->onSleep = function (int $wait): void {
            if ($wait === 1) {
                $this->h->refresher->request(Harness::ctx(), $this->conn);
                $this->h->connection->executeStatement('UPDATE ' . (new TableNames())->refreshState() . ' SET lease_holder = ?', ['thief']);
            }
        };
        self::assertSame(RefreshReport::SKIP_RUNNING, $this->h->refresher->refreshNow(Harness::ctx(), $this->conn)->skipReason);
        self::assertSame([['acme', $this->conn->value, 'follow_up']], $this->h->queue->sent);
        $this->h->sleeper->onSleep = null;

        // A queue that cannot take the resend does not fail the run (best effort).
        $this->h->clock->sleep(400);
        $this->h->sleeper->waits   = [];
        $this->h->sleeper->onSleep = function (int $wait): void {
            if ($wait === 1) {
                $this->h->refresher->request(Harness::ctx(), $this->conn);
                $this->h->queue->fail = true;
            }
        };
        self::assertSame(RefreshOutcome::Refreshed, $this->h->refresher->refreshNow(Harness::ctx(), $this->conn)->outcome);
        self::assertTrue($this->h->logger->has('DNS kit could not send a request made during a refresh.'));
        $this->h->sleeper->onSleep = null;

        $this->h->queue->fail = true;
        $this->h->clock->sleep(400);
        $this->h->refresher->followUp(new TenantRef('acme'), $this->conn);
        self::assertTrue($this->h->logger->has('DNS kit could not request the follow-up refresh of a write.'));
    }

    #[Test]
    public function tenantAndScheduledRunsCoverEveryActiveConnection(): void
    {
        $other   = new ConnectionId($this->h->connect('globex', 'Other'));
        $reports = $this->h->refresher->refreshTenant(Harness::ctx());
        self::assertCount(1, $reports);
        $gone = new ConnectionId($this->h->connect('acme', 'Gone'));
        $this->h->connection->executeStatement("UPDATE nowo_dns_connection SET status = 'removing' WHERE id = ?", [$gone->value]);
        $skipped = [];
        foreach ($this->h->refresher->refreshTenant(Harness::ctx()) as $report) {
            $skipped[$report->connection->value] = $report->skipReason;
        }
        self::assertSame(RefreshReport::SKIP_CONNECTION, $skipped[$gone->value], 'one removed connection does not stop the others');
        self::assertNull($skipped[$this->conn->value]);
        $this->h->checker->disabled = ['globex'];
        $all                        = $this->h->refresher->refreshAll();
        self::assertSame([RefreshOutcome::Refreshed, RefreshOutcome::Skipped], $this->outcomes($all, [$this->conn, $other]));
        self::assertSame([], $this->h->refresher->refreshAll(true), 'no pending request');
        $this->h->checker->disabled = [];
        self::assertSame(2, $this->h->refresher->enqueueAll());
        self::assertCount(2, $this->h->refresher->refreshAll(true));
    }

    #[Test]
    public function accessIsCheckedForPeopleAndSkippedForSystemRuns(): void
    {
        $this->h->checker->grants = [];
        foreach ([fn (): RefreshReport => $this->h->refresher->refreshNow(Harness::ctx(), $this->conn), fn (): bool => $this->h->refresher->request(Harness::ctx(), $this->conn), fn (): array => $this->h->refresher->refreshTenant(Harness::ctx())] as $call) {
            try {
                $call();
                self::fail('denied');
            } catch (DnsAccessDeniedException) {
            }
        }
        self::assertSame(RefreshOutcome::Refreshed, $this->h->refresher->refreshNow(Harness::system(), $this->conn)->outcome);
        $this->h->checker->grants = ['*|*|*'];
        self::assertSame(RefreshReport::SKIP_CONNECTION, $this->h->refresher->refreshNow(Harness::system('globex'), $this->conn)->skipReason);
        $this->h->checker->disabled = ['acme'];
        self::assertSame(RefreshReport::SKIP_GATE, $this->h->refresher->refreshNow(Harness::system(), $this->conn)->skipReason);
        $this->h->checker->disabled = [];
        $this->expectException(DnsNotFoundException::class);
        $this->h->refresher->refreshNow(Harness::ctx('globex'), $this->conn);
    }

    #[Test]
    public function lockConflictsAndUnexpectedFailuresAreRecorded(): void
    {
        $this->h->runner->failNext(2);
        $report = $this->h->refresher->refreshNow(Harness::ctx(), $this->conn);
        self::assertSame('CONFLICT_001', $report->errorCode);
        self::assertSame('apply', $this->h->snapshot->state(new TenantRef('acme'), $this->conn)?->lastErrorDetail['phase']);

        $this->h->runner->failNext(2, 3);
        self::assertSame('CONFLICT_001', $this->h->refresher->refreshNow(Harness::ctx(), $this->conn)->errorCode);
        self::assertTrue($this->h->logger->has('DNS kit could not record a failed refresh (lock conflict).'));

        $this->h->clock->sleep(400);
        // ZMY-I2 (0.3.2): an anonymous exception class is stored and logged without its NUL byte and file path.
        $this->h->sleeper->onSleep = static function (): never {
            throw new class('boom') extends RuntimeException {};
        };
        try {
            $this->h->refresher->refreshNow(Harness::ctx(), $this->conn);
            self::fail('rethrown');
        } catch (RuntimeException $e) {
            self::assertSame('boom', $e->getMessage());
        }
        $state = $this->h->snapshot->state(new TenantRef('acme'), $this->conn);
        self::assertSame(['DNS_009', 'RuntimeException@anonymous'], [$state?->lastErrorCode, $state?->lastErrorDetail['exception_class'] ?? null]);
        $failedLog = array_values(array_filter($this->h->logger->records, static fn (array $r): bool => $r['message'] === 'DNS kit refresh failed.'));
        self::assertSame('RuntimeException@anonymous', $failedLog[count($failedLog) - 1]['context']['exception_class'] ?? null);

        $this->h->sleeper->onSleep = null;
        $this->h->audit->fail      = true;
        $this->h->api->queue(FakeCloudflareApi::error(500, 1000));
        $this->h->settings->settings = new DnsKitSettings(auditFailMode: DnsKitSettings::AUDIT_STRICT);
        self::assertSame('DNS_008', $this->h->refresher->refreshNow(Harness::ctx(), $this->conn)->errorCode);
        self::assertTrue($this->h->logger->has('DNS kit could not publish a failed refresh.'));
    }

    #[Test]
    public function aHundredZonesCostTheBudgetedCalls(): void
    {
        for ($i = 0; $i < 98; ++$i) {
            $this->h->api->addZone(Harness::ACC1, 'z' . $i . '.example');
        }
        $before = count($this->h->api->requests);
        $report = $this->h->refresher->refreshNow(Harness::system(), $this->conn);
        self::assertSame([RefreshOutcome::Refreshed, 100], [$report->outcome, $report->zoneCount]);
        // SC-002 in calls: 2 zone pages of 50 + 100 × (SSL + registrar + one record page).
        self::assertSame(2 + 100 * 3, count($this->h->api->requests) - $before);
    }

    #[Test]
    public function pagesOfTheSnapshotAreBounded(): void
    {
        $this->h->refresher->refreshNow(Harness::ctx(), $this->conn);
        $page = $this->h->reader->zones(Harness::ctx(), new ZoneFilter(), new PageRequest(2, 1));
        self::assertSame([2, 2, 'example.org'], [$page->total, $page->pages(), $page->items[0]->name->value]);
    }

    /**
     * The zone list answer of the fake (for a queued sequence).
     */
    private function okZones(FakeCloudflareApi $api): MockResponse
    {
        $zones = [];
        foreach ($api->zones() as $zone) {
            unset($zone['ssl'], $zone['registrar_expires_at']);
            $zones[] = $zone;
        }

        return new MockResponse((string) json_encode(['success' => true, 'errors' => [], 'messages' => [], 'result' => $zones, 'result_info' => ['page' => 1, 'per_page' => 50, 'count' => count($zones), 'total_count' => count($zones), 'total_pages' => 1]]), ['http_code' => 200]);
    }

    /**
     * The outcomes of the reports of the given connections, in that order.
     *
     * @param list<RefreshReport> $reports
     * @param list<ConnectionId> $order
     *
     * @return list<RefreshOutcome>
     */
    private function outcomes(array $reports, array $order): array
    {
        $by = [];
        foreach ($reports as $report) {
            $by[$report->connection->value] = $report->outcome;
        }

        return array_map(static fn (ConnectionId $id): RefreshOutcome => $by[$id->value], $order);
    }
}
