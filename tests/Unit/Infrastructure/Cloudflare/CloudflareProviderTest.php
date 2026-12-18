<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Tests\Unit\Infrastructure\Cloudflare;

use Nowo\DnsKitBundle\Domain\Dto\DnsRecord;
use Nowo\DnsKitBundle\Domain\Dto\ProviderAccount;
use Nowo\DnsKitBundle\Domain\Dto\RecordInput;
use Nowo\DnsKitBundle\Domain\Dto\RecordPatch;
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
use Nowo\DnsKitBundle\Domain\Exception\DnsRateLimitedException;
use Nowo\DnsKitBundle\Domain\Value\DnsApiToken;
use Nowo\DnsKitBundle\Domain\Value\Priority;
use Nowo\DnsKitBundle\Domain\Value\ProviderRecordId;
use Nowo\DnsKitBundle\Domain\Value\ProviderZoneId;
use Nowo\DnsKitBundle\Domain\Value\RecordContent;
use Nowo\DnsKitBundle\Domain\Value\RecordName;
use Nowo\DnsKitBundle\Domain\Value\Ttl;
use Nowo\DnsKitBundle\Infrastructure\Cloudflare\Backoff;
use Nowo\DnsKitBundle\Infrastructure\Cloudflare\CloudflareClient;
use Nowo\DnsKitBundle\Infrastructure\Cloudflare\CloudflareDnsProvider;
use Nowo\DnsKitBundle\Infrastructure\Cloudflare\CloudflareMapper;
use Nowo\DnsKitBundle\Testing\FakeCloudflareApi;
use Nowo\DnsKitBundle\Testing\StaticDnsLookup;
use Nowo\DnsKitBundle\Tests\Support\FixedSettings;
use Nowo\OutboundUrlGuardBundle\Guard\OutboundUrlGuard;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

use function array_map;
use function json_encode;

/**
 * The Cloudflare adapter's branches against the fake API: account-owned tokens, scope probes, enrichment gaps,
 * structured content (CAA, SRV), unmanaged types, and malformed answers (all shapes **to verify against the Cloudflare
 * docs**).
 */
final class CloudflareProviderTest extends TestCase
{
    private const ACC = 'a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1';

    private FakeCloudflareApi $api;

    private CloudflareDnsProvider $provider;

    protected function setUp(): void
    {
        $this->api      = (new FakeCloudflareApi())->addAccount(self::ACC, 'Acme');
        $clock          = new MockClock('2026-12-01 10:00:00');
        $this->provider = new CloudflareDnsProvider(new CloudflareClient(new MockHttpClient($this->api), new OutboundUrlGuard(false, true, new StaticDnsLookup()), new FixedSettings(), new Backoff(false, $clock)), $clock);
    }

    #[Test]
    public function accountOwnedTokensAndScopeProbes(): void
    {
        $this->api->addToken('account_owned_token_0123456789', [self::ACC], ['account_read', 'zone_read'], 'active', self::ACC);
        $this->api->addZone(self::ACC, 'example.com', 'active', ['#zone:read']);
        $check = $this->provider->verifyToken(new DnsApiToken('account_owned_token_0123456789'));
        self::assertSame(TokenStatus::Active, $check->status);
        self::assertSame('2030-01-01', $check->expiresOn?->format('Y-m-d'));
        self::assertSame(ScopeState::Present, $check->scope(DnsScope::ZoneRead));
        self::assertSame(ScopeState::Missing, $check->scope(DnsScope::DnsRead));
        self::assertSame(ScopeState::Missing, $check->scope(DnsScope::ZoneSettingsRead));
        self::assertSame(ScopeState::Missing, $check->scope(DnsScope::RegistrarRead));
        self::assertSame(ScopeState::Missing, $check->scope(DnsScope::DnsEdit));

        // A token that sees no account cannot be checked as an account token: Invalid.
        $this->api->addToken('no_account_token_0123456789ab', [], ['zone_read'], 'active', self::ACC);
        self::assertSame(TokenStatus::Invalid, $this->provider->verifyToken(new DnsApiToken('no_account_token_0123456789ab'))->status);
        $this->api->addToken('disabled_token_0123456789abcd', [self::ACC], ['zone_read'], 'disabled');
        $disabled = $this->provider->verifyToken(new DnsApiToken('disabled_token_0123456789abcd'));
        self::assertSame(TokenStatus::Disabled, $disabled->status);

        // A rate limit during a probe fails the check; other probe refusals are Unknown.
        $this->api->addToken('probe_token_0123456789abcdefg', [self::ACC]);
        $this->api->queue($this->okResponse(['id' => 'x', 'status' => 'active']), $this->okResponse([['id' => self::ACC, 'name' => 'Acme']], ['page' => 1, 'total_pages' => 1]), new MockResponse('{}', ['http_code' => 429]));
        try {
            $this->provider->verifyToken(new DnsApiToken('probe_token_0123456789abcdefg'));
            self::fail('rate limited');
        } catch (DnsRateLimitedException) {
        }
        // An empty account list: the zones stand in for the accounts (none here), the zone probe is refused (Unknown).
        $this->api->queue($this->okResponse(['id' => 'x', 'status' => 'active']), $this->okResponse([], ['page' => 1, 'total_pages' => 1]), $this->okResponse([]), FakeCloudflareApi::error(400, 1));
        self::assertSame(ScopeState::Unknown, $this->provider->verifyToken(new DnsApiToken('probe_token_0123456789abcdefg'))->scope(DnsScope::ZoneRead));
        $this->api->queue($this->okResponse('not an object'));
        try {
            $this->provider->verifyToken(new DnsApiToken('probe_token_0123456789abcdefg'));
            self::fail('malformed');
        } catch (DnsProviderResponseException) {
        }
    }

    #[Test]
    public function enrichmentGapsAndStructuredRecords(): void
    {
        $this->api->addToken('limited_token_0123456789abcde', [self::ACC], ['zone_read', 'dns_read', 'dns_edit']);
        $token = new DnsApiToken('limited_token_0123456789abcde');
        $zone  = $this->provider->findZone($token, new ProviderZoneId($this->api->addZone(self::ACC, 'example.com')));
        self::assertNotNull($zone);
        self::assertSame([ZoneStatus::Active, ZoneType::Full, 'Free Website', 'Acme'], [$zone->status, $zone->type, $zone->planName, $zone->accountName]);
        $details = $this->provider->zoneDetails($token, $zone);
        self::assertSame([ZoneDetails::SSL_MODE => EnrichmentGap::ScopeMissing, ZoneDetails::REGISTRAR_EXPIRES_ON => EnrichmentGap::ScopeMissing], $details->gaps);
        $this->api->queue(FakeCloudflareApi::error(404, 7003), $this->okResponse(['expires_at' => 'soon']));
        self::assertSame([ZoneDetails::SSL_MODE => EnrichmentGap::NotAvailable, ZoneDetails::REGISTRAR_EXPIRES_ON => EnrichmentGap::NotAvailable], $this->provider->zoneDetails($token, $zone)->gaps);
        $this->api->queue($this->okResponse(['value' => 'strict']), FakeCloudflareApi::error(404, 7003));
        $details = $this->provider->zoneDetails($token, $zone);
        self::assertSame([SslMode::Strict, [ZoneDetails::REGISTRAR_EXPIRES_ON => EnrichmentGap::NotAvailable]], [$details->sslMode, $details->gaps]);

        $caa = $this->provider->createRecord($token, $zone->id, new RecordInput(new RecordName('example.com'), RecordContent::of(RecordType::CAA, '0 issue "letsencrypt.org"'), new Ttl(1)));
        self::assertSame('0 issue "letsencrypt.org"', $caa->content->value);
        $srv = $this->provider->createRecord($token, $zone->id, new RecordInput(new RecordName('_sip._tcp.example.com'), RecordContent::of(RecordType::SRV, '5 5060 sip.example.com'), new Ttl(1), null, new Priority(10)));
        self::assertSame([10, '5 5060 sip.example.com'], [$srv->priority?->value, $srv->content->value]);
        $srv2 = $this->provider->updateRecord($token, $zone->id, $srv->id, new RecordPatch(priority: new Priority(20)));
        self::assertSame(20, $srv2->priority?->value);
        $srv3 = $this->provider->updateRecord($token, $zone->id, $srv->id, new RecordPatch(RecordContent::of(RecordType::SRV, '1 5061 sip.example.com')));
        self::assertSame('1 5061 sip.example.com', $srv3->content->value);
        $mx = $this->provider->createRecord($token, $zone->id, new RecordInput(new RecordName('example.com'), RecordContent::of(RecordType::MX, 'mx.example.com'), new Ttl(1), null, new Priority(5), 'main'));
        self::assertSame([5, 'main'], [$this->provider->updateRecord($token, $zone->id, $mx->id, new RecordPatch(priority: new Priority(5)))->priority?->value, $mx->comment]);
        $this->api->addRecord($zone->id->value, ['type' => 'TXT', 'name' => 'q.example.com', 'content' => '"quoted value"']);
        $this->api->addRecord($zone->id->value, ['type' => 'NS', 'name' => 'example.com', 'content' => 'ns.example.net']);
        $records = $this->provider->listRecords($token, $zone->id);
        self::assertCount(4, $records->items, 'the NS record is skipped');
        self::assertContains('quoted value', array_map(static fn (DnsRecord $r): string => $r->content->value, $records->items));
        self::assertNull($this->provider->findRecord($token, $zone->id, new ProviderRecordId('0123456789abcdef0123456789abcdef')));

        $this->api->queue($this->okResponse(['id' => '0123456789abcdef0123456789abcdef', 'zone_id' => $zone->id->value, 'type' => 'NS', 'name' => 'example.com', 'content' => 'x']));
        try {
            $this->provider->createRecord($token, $zone->id, new RecordInput(new RecordName('example.com'), RecordContent::of(RecordType::TXT, 'x'), new Ttl(1)));
            self::fail('unmanaged type in a write answer');
        } catch (DnsProviderResponseException) {
        }
        $this->api->queue($this->okResponse(['not' => 'a list']));
        try {
            $this->provider->listZones($token);
            self::fail('not a list');
        } catch (DnsProviderResponseException) {
        }
    }

    #[Test]
    public function theMapperRefusesMalformedObjects(): void
    {
        $zone = new ProviderZoneId('0123456789abcdef0123456789abcdef');
        foreach ([
            static fn (): Zone => CloudflareMapper::zone('x'),
            static fn (): Zone => CloudflareMapper::zone(['id' => '0123456789abcdef0123456789abcdef', 'name' => 'localhost', 'account' => ['id' => '0123456789abcdef0123456789abcdef']]),
            static fn (): Zone => CloudflareMapper::zone(['id' => 'nope', 'name' => 'example.com']),
            static fn (): ProviderAccount => CloudflareMapper::account(1),
            static fn (): ?\Nowo\DnsKitBundle\Domain\Dto\DnsRecord => CloudflareMapper::record(null, $zone),
            static fn (): ?\Nowo\DnsKitBundle\Domain\Dto\DnsRecord => CloudflareMapper::record(['id' => '0123456789abcdef0123456789abcdef', 'type' => 'A', 'name' => 'a.example.com', 'content' => 'not-an-ip', 'ttl' => 1], $zone),
            static fn (): ?\Nowo\DnsKitBundle\Domain\Dto\DnsRecord => CloudflareMapper::record(['id' => '0123456789abcdef0123456789abcdef', 'type' => 'MX', 'name' => 'a.example.com', 'content' => 'mx.example.com', 'ttl' => 1], $zone),
        ] as $call) {
            try {
                $call();
                self::fail('malformed');
            } catch (DnsProviderResponseException) {
            }
        }
        $srv = CloudflareMapper::record(['id' => '0123456789abcdef0123456789abcdef', 'type' => 'SRV', 'name' => '_x._tcp.example.com', 'data' => ['priority' => 3, 'weight' => 1, 'port' => 80, 'target' => 'a.example.com'], 'ttl' => 1, 'proxied' => 'no'], $zone);
        self::assertSame([3, null], [$srv?->priority?->value, $srv?->proxied]);
        self::assertSame(SslMode::Unknown, CloudflareMapper::sslMode(['value' => 'odd']));
        self::assertSame(SslMode::Unknown, CloudflareMapper::sslMode(null));
        self::assertNull(CloudflareMapper::date('2026-02-30T99:99:99Z'));
        self::assertNull(CloudflareMapper::date('yesterday'));
        self::assertSame('2026-01-02 03:04:05', CloudflareMapper::date('2026-01-02T04:04:05+01:00')?->format('Y-m-d H:i:s'));
        self::assertNull(CloudflareMapper::pages(['page' => '1']));
        $min = CloudflareMapper::zone(['id' => '0123456789abcdef0123456789abcdef', 'name' => 'example.com', 'status' => 'weird', 'type' => 'odd', 'name_servers' => ['ok.example.net', "bad\u{0000}", 5], 'account' => ['id' => '0123456789abcdef0123456789abcdef', 'name' => "\u{202E}"], 'plan' => ['name' => "\xC3\x28"]]);
        self::assertSame([ZoneStatus::Unknown, ZoneType::Unknown, ['ok.example.net'], null, null], [$min->status, $min->type, $min->nameServers, $min->accountName, $min->planName]);
    }

    /**
     * @param array<string, int> $info
     */
    private function okResponse(mixed $result, array $info = []): MockResponse
    {
        $body = ['success' => true, 'errors' => [], 'result' => $result];
        if ($info !== []) {
            $body['result_info'] = $info;
        }

        return new MockResponse((string) json_encode($body), ['http_code' => 200]);
    }
}
