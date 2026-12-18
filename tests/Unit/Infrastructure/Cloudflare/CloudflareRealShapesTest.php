<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Tests\Unit\Infrastructure\Cloudflare;

use Nowo\DnsKitBundle\Domain\Dto\DnsRecord;
use Nowo\DnsKitBundle\Domain\Dto\SnapshotWarning;
use Nowo\DnsKitBundle\Domain\Dto\Zone;
use Nowo\DnsKitBundle\Domain\Dto\ZoneDetails;
use Nowo\DnsKitBundle\Domain\Enum\DnsScope;
use Nowo\DnsKitBundle\Domain\Enum\EnrichmentGap;
use Nowo\DnsKitBundle\Domain\Enum\RecordType;
use Nowo\DnsKitBundle\Domain\Enum\ScopeState;
use Nowo\DnsKitBundle\Domain\Enum\SslMode;
use Nowo\DnsKitBundle\Domain\Enum\TokenStatus;
use Nowo\DnsKitBundle\Domain\Enum\ZoneStatus;
use Nowo\DnsKitBundle\Domain\Enum\ZoneType;
use Nowo\DnsKitBundle\Domain\Exception\DnsProviderResponseException;
use Nowo\DnsKitBundle\Domain\Value\DnsApiToken;
use Nowo\DnsKitBundle\Domain\Value\ProviderZoneId;
use Nowo\DnsKitBundle\Infrastructure\Cloudflare\Backoff;
use Nowo\DnsKitBundle\Infrastructure\Cloudflare\CloudflareClient;
use Nowo\DnsKitBundle\Infrastructure\Cloudflare\CloudflareDnsProvider;
use Nowo\DnsKitBundle\Infrastructure\Cloudflare\CloudflareMapper;
use Nowo\DnsKitBundle\Testing\FakeCloudflareApi;
use Nowo\DnsKitBundle\Testing\StaticDnsLookup;
use Nowo\DnsKitBundle\Tests\Support\CloudflareFixtures;
use Nowo\DnsKitBundle\Tests\Support\FixedSettings;
use Nowo\OutboundUrlGuardBundle\Guard\OutboundUrlGuard;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

use function array_map;
use function count;
use function json_encode;
use function str_repeat;

/**
 * The Cloudflare adapter against realistic API v4 answers (0.3.1, fixtures under `tests/Fixtures/Cloudflare`, shapes
 * from the Cloudflare OpenAPI schema, no real account data): multi-page zones with every documented field, records of
 * every type, unmanaged and malformed records skipped with warnings, optional sections refused for lack of
 * permission, and a user token whose account list is empty or odd.
 */
final class CloudflareRealShapesTest extends TestCase
{
    private FakeCloudflareApi $api;

    private CloudflareDnsProvider $provider;

    private DnsApiToken $token;

    protected function setUp(): void
    {
        $this->api      = new FakeCloudflareApi();
        $clock          = new MockClock('2026-12-18 10:00:00');
        $this->provider = new CloudflareDnsProvider(new CloudflareClient(new MockHttpClient($this->api), new OutboundUrlGuard(false, true, new StaticDnsLookup()), new FixedSettings(), new Backoff(false, $clock)), $clock);
        $this->token    = new DnsApiToken('fixture_token_0123456789abcdef');
    }

    #[Test]
    public function aMultiPageZoneListWithEveryFieldIsRead(): void
    {
        $this->api->queue(CloudflareFixtures::response('zones-page-1'), CloudflareFixtures::response('zones-page-2'));
        $first = $this->provider->listZones($this->token);
        self::assertSame('2', $first->nextCursor);
        self::assertSame([], $first->warnings);
        $zone = $first->items[0];
        self::assertSame([CloudflareFixtures::ZONE_A, 'example.com', ZoneStatus::Active, false, ZoneType::Full, 'Free Website'], [$zone->id->value, $zone->name->value, $zone->status, $zone->paused, $zone->type, $zone->planName]);
        self::assertSame([['ada.ns.cloudflare.com', 'bob.ns.cloudflare.com'], ['ns1.registrar.example', 'ns2.registrar.example'], 'example registrar, inc.'], [$zone->nameServers, $zone->originalNameServers, $zone->originalRegistrar]);
        self::assertSame([CloudflareFixtures::ACCOUNT, 'Example Account'], [$zone->accountId->value, $zone->accountName]);
        self::assertSame(['2014-01-01 05:20:00', '2014-01-02 00:01:00'], [$zone->createdOn?->format('Y-m-d H:i:s'), $zone->activatedOn?->format('Y-m-d H:i:s')]);
        self::assertSame([ZoneStatus::Pending, true, ZoneType::Partial, null], [$first->items[1]->status, $first->items[1]->paused, $first->items[1]->type, $first->items[1]->activatedOn]);

        $second = $this->provider->listZones($this->token, '2');
        self::assertNull($second->nextCursor);
        self::assertSame(['example.org'], array_map(static fn (Zone $z): string => $z->name->value, $second->items), 'the malformed zone is skipped');
        self::assertSame(ZoneStatus::Moved, $second->items[0]->status);
        self::assertEquals([new SnapshotWarning(SnapshotWarning::ZONE_MALFORMED, 1, null, null, 'zone_name_invalid')], $second->warnings);
    }

    #[Test]
    public function recordsOfEveryTypeAreReadOrSkippedWithWarnings(): void
    {
        $this->api->queue(CloudflareFixtures::response('dns-records-all-types'));
        $page = $this->provider->listRecords($this->token, new ProviderZoneId(CloudflareFixtures::ZONE_A));
        self::assertNull($page->nextCursor);
        self::assertSame(25, $page->total);
        self::assertSame(['A', 'AAAA', 'CNAME', 'MX', 'TXT', 'TXT', 'CAA', 'SRV'], array_map(static fn (DnsRecord $r): string => $r->type->value, $page->items));
        [$a, $aaaa, , $mx, $spf, $dkim, $caa, $srv] = $page->items;
        self::assertSame([true, true, 'Domain verification record'], [$a->proxied, $a->proxiable, $a->comment]);
        self::assertSame('2001:db8::1', $aaaa->content->value, 'canonical IPv6');
        self::assertSame([10, 'mx1.example.net'], [$mx->priority?->value, $mx->content->value]);
        self::assertSame('v=spf1 include:_spf.example.net -all', $spf->content->value);
        self::assertSame('v=DKIM1; k=rsa; p=' . str_repeat('M', 300), $dkim->content->value, 'split character strings joined back');
        self::assertSame('0 issue "letsencrypt.org"', $caa->content->value);
        self::assertSame([10, '5 5060 sip.example.com'], [$srv->priority?->value, $srv->content->value]);

        $unsupported = [];
        $malformed   = [];
        foreach ($page->warnings as $warning) {
            if ($warning->code === SnapshotWarning::RECORD_TYPE_UNSUPPORTED) {
                $unsupported[(string) $warning->recordType] = $warning->count;
            } else {
                $malformed[] = [$warning->code, $warning->recordType, $warning->reason, $warning->count];
            }
        }
        self::assertSame(['HTTPS' => 1, 'SVCB' => 1, 'TLSA' => 1, 'URI' => 1, 'LOC' => 1, 'CERT' => 1, 'DS' => 1, 'DNSKEY' => 1, 'NAPTR' => 1, 'SSHFP' => 1, 'SMIMEA' => 1, 'NS' => 1, 'PTR' => 1, 'OPENPGPKEY' => 1], $unsupported);
        self::assertSame([
            [SnapshotWarning::RECORD_MALFORMED, 'A', 'content_invalid', 1],
            [SnapshotWarning::RECORD_MALFORMED, 'MX', 'id_invalid', 1],
            [SnapshotWarning::RECORD_MALFORMED, null, 'not_object', 1],
        ], $malformed);
    }

    #[Test]
    public function aSecondRecordPageIsFollowed(): void
    {
        $this->api->queue(CloudflareFixtures::response('dns-records-page-1'), CloudflareFixtures::response('dns-records-page-2'));
        $zone  = new ProviderZoneId(CloudflareFixtures::ZONE_B);
        $first = $this->provider->listRecords($this->token, $zone);
        self::assertSame(['2', 4, 3], [$first->nextCursor, $first->total, count($first->items)]);
        $second = $this->provider->listRecords($this->token, $zone, '2');
        self::assertSame([null, [RecordType::CNAME]], [$second->nextCursor, array_map(static fn (DnsRecord $r): RecordType => $r->type, $second->items)]);
    }

    #[Test]
    public function optionalSectionsDegradeWhenThePermissionIsMissing(): void
    {
        $this->api->queue(CloudflareFixtures::response('zones-page-1'));
        $zone = $this->provider->listZones($this->token)->items[0];

        // SSL readable, registrar 403 (code 10000).
        $this->api->queue(CloudflareFixtures::response('zone-setting-ssl'), CloudflareFixtures::response('registrar-403', 403));
        $details = $this->provider->zoneDetails($this->token, $zone);
        self::assertSame([SslMode::Strict, null, [ZoneDetails::REGISTRAR_EXPIRES_ON => EnrichmentGap::ScopeMissing]], [$details->sslMode, $details->registrarExpiresOn, $details->gaps]);
        self::assertEquals([new SnapshotWarning(SnapshotWarning::SECTION_UNAVAILABLE, 1, null, ZoneDetails::REGISTRAR_EXPIRES_ON, SnapshotWarning::REASON_PERMISSION)], $details->warnings);
        self::assertStringEndsWith('/accounts/' . CloudflareFixtures::ACCOUNT . '/registrar/registrations/example.com', $this->api->requests[2]['url']);

        // A per-setting error (400, code 1015) and a refusal with an authentication code (400, 9109): never fatal.
        $this->api->queue(CloudflareFixtures::response('zone-setting-error', 400), CloudflareFixtures::response('registrar-9109', 400));
        $details = $this->provider->zoneDetails($this->token, $zone);
        self::assertSame([null, [ZoneDetails::SSL_MODE => EnrichmentGap::NotAvailable, ZoneDetails::REGISTRAR_EXPIRES_ON => EnrichmentGap::ScopeMissing]], [$details->sslMode, $details->gaps]);
        self::assertCount(1, $details->warnings);

        // Both readable.
        $this->api->queue(CloudflareFixtures::response('zone-setting-ssl'), CloudflareFixtures::response('registrar-registration'));
        $details = $this->provider->zoneDetails($this->token, $zone);
        self::assertSame(['2027-01-15', [], []], [$details->registrarExpiresOn?->format('Y-m-d'), $details->gaps, $details->warnings]);
    }

    #[Test]
    public function aUserTokenWithAnEmptyOrOddAccountListIsChecked(): void
    {
        foreach (['accounts-empty', 'accounts-odd'] as $accounts) {
            $this->api->queue(
                CloudflareFixtures::response('user-token-verify'),
                CloudflareFixtures::response($accounts),
                CloudflareFixtures::response('zones-page-1'),
                CloudflareFixtures::response('zones-page-1'),
                CloudflareFixtures::response('dns-records-empty'),
                CloudflareFixtures::response('zone-setting-ssl'),
                CloudflareFixtures::response('registrar-403', 403),
            );
            $check = $this->provider->verifyToken($this->token);
            self::assertSame([TokenStatus::Active, [], null], [$check->status, $check->accounts, $check->expiresOn], $accounts);
            self::assertSame(ScopeState::Unknown, $check->scope(DnsScope::AccountRead), 'an empty list proves nothing');
            self::assertSame([ScopeState::Present, ScopeState::Present, ScopeState::Present, ScopeState::Missing], [$check->scope(DnsScope::ZoneRead), $check->scope(DnsScope::DnsRead), $check->scope(DnsScope::ZoneSettingsRead), $check->scope(DnsScope::RegistrarRead)], 'the registrar probe runs on the zones\' account');
            self::assertSame([ScopeState::Missing, ScopeState::Present], [$check->scope(DnsScope::ZoneEdit), $check->scope(DnsScope::DnsEdit)], 'legacy zone permissions');
        }
        self::assertStringEndsWith('/accounts/' . CloudflareFixtures::ACCOUNT . '/registrar/registrations?per_page=5', $this->api->requests[6]['url']);
    }

    #[Test]
    public function unreadableAccountsAreLeftOut(): void
    {
        // A malformed account row is left out of the list; the zones' accounts skip a zone without a readable one.
        $this->api->queue(
            CloudflareFixtures::response('user-token-verify'),
            new MockResponse((string) json_encode(['success' => true, 'errors' => [], 'result' => ['x', ['id' => 'bad']], 'result_info' => ['page' => 1, 'total_pages' => 1]]), ['http_code' => 200]),
            new MockResponse((string) json_encode(['success' => true, 'errors' => [], 'result' => [['id' => CloudflareFixtures::ZONE_A, 'account' => 'none'], 'x']]), ['http_code' => 200]),
            FakeCloudflareApi::error(403, 9109),
        );
        $check = $this->provider->verifyToken($this->token);
        self::assertSame([[], ScopeState::Unknown, ScopeState::Missing], [$check->accounts, $check->scope(DnsScope::AccountRead), $check->scope(DnsScope::ZoneRead)]);

        // The zones cannot be listed either: no account to reach.
        $this->api->queue(CloudflareFixtures::response('user-token-verify'), CloudflareFixtures::response('accounts-empty'), FakeCloudflareApi::error(403, 9109), FakeCloudflareApi::error(403, 9109));
        self::assertSame(ScopeState::Unknown, $this->provider->verifyToken($this->token)->scope(DnsScope::RegistrarRead));
    }

    #[Test]
    public function warningsMergeWithinBoundsAndReadBackSafely(): void
    {
        $many = [];
        for ($i = 0; $i < SnapshotWarning::MAX + 5; ++$i) {
            $many[] = new SnapshotWarning(SnapshotWarning::RECORD_TYPE_UNSUPPORTED, 1, 'T' . $i);
        }
        $merged = SnapshotWarning::merge($many, [new SnapshotWarning(SnapshotWarning::RECORD_TYPE_UNSUPPORTED, 2, 'T0')]);
        self::assertCount(SnapshotWarning::MAX, $merged);
        self::assertSame(3, $merged[0]->count);
        $back = SnapshotWarning::listFromArray([$merged[0]->toArray(), 'x', ['code' => 'bad code!', 'count' => 1], ['code' => 'ok', 'count' => 0], ['code' => 'ok', 'count' => 2, 'record_type' => '<b>', 'section' => 7]]);
        self::assertEquals([$merged[0], new SnapshotWarning('ok', 2)], $back);
        self::assertSame([], SnapshotWarning::listFromArray('not a list'));
    }

    #[Test]
    public function singleObjectAnswersStayStrictAndTheMapperHelpersAreBounded(): void
    {
        $zone = new ProviderZoneId(CloudflareFixtures::ZONE_A);
        try {
            CloudflareMapper::record(['id' => CloudflareFixtures::ZONE_A, 'type' => 'A', 'name' => 'a.example.com', 'content' => 'x', 'ttl' => 1], $zone);
            self::fail('a malformed record of a write answer');
        } catch (DnsProviderResponseException $e) {
            self::assertSame([DnsProviderResponseException::RESULT_INVALID, 0], [$e->reason, $e->status]);
        }
        self::assertNull(CloudflareMapper::record(['type' => 'OPENPGPKEY'], $zone), 'an unmanaged type is still null');
        $escaped = CloudflareMapper::listedRecord(['id' => CloudflareFixtures::ZONE_A, 'type' => 'TXT', 'name' => 'a.example.com', 'content' => '"a\\"b" "c"', 'ttl' => 300], $zone);
        self::assertInstanceOf(DnsRecord::class, $escaped);
        self::assertSame('"a\\"b" "c"', $escaped->content->value, 'escaped strings are kept as sent');
        $srv = CloudflareMapper::listedRecord(['id' => CloudflareFixtures::ZONE_A, 'type' => 'SRV', 'name' => '_x._tcp.example.com', 'content' => '10 5 80 a.example.com', 'priority' => 10, 'ttl' => 1], $zone);
        self::assertInstanceOf(DnsRecord::class, $srv);
        self::assertSame('5 80 a.example.com', $srv->content->value, 'an SRV content without data');
        $odd = CloudflareMapper::listedRecord(['type' => 'weird type!'], $zone);
        self::assertInstanceOf(SnapshotWarning::class, $odd);
        self::assertSame('OTHER', $odd->recordType);
    }
}
