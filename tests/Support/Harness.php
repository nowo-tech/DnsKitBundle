<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Tests\Support;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManager;
use Nowo\DnsKitBundle\Application\ConnectionAccess;
use Nowo\DnsKitBundle\Application\DnsConnectionService;
use Nowo\DnsKitBundle\Application\DnsKitGuard;
use Nowo\DnsKitBundle\Application\DnsRecordService;
use Nowo\DnsKitBundle\Application\DnsWriteExecutor;
use Nowo\DnsKitBundle\Application\DnsZoneService;
use Nowo\DnsKitBundle\Application\ProviderRegistry;
use Nowo\DnsKitBundle\Application\SecretRotation;
use Nowo\DnsKitBundle\Domain\Dto\DnsCommandContext;
use Nowo\DnsKitBundle\Domain\Port\DnsSecretBoxInterface;
use Nowo\DnsKitBundle\Domain\Value\ActorRef;
use Nowo\DnsKitBundle\Domain\Value\ConnectionLabel;
use Nowo\DnsKitBundle\Domain\Value\DnsApiToken;
use Nowo\DnsKitBundle\Domain\Value\IdempotencyKey;
use Nowo\DnsKitBundle\Domain\Value\TenantRef;
use Nowo\DnsKitBundle\Infrastructure\Cloudflare\Backoff;
use Nowo\DnsKitBundle\Infrastructure\Cloudflare\CloudflareClient;
use Nowo\DnsKitBundle\Infrastructure\Cloudflare\CloudflareDnsProvider;
use Nowo\DnsKitBundle\Infrastructure\Dbal\ConnectionOnlyRegistry;
use Nowo\DnsKitBundle\Infrastructure\Dbal\DbalConnectionStore;
use Nowo\DnsKitBundle\Infrastructure\Dbal\DbalWriteLog;
use Nowo\DnsKitBundle\Infrastructure\Dbal\DbalWriteRunner;
use Nowo\DnsKitBundle\Infrastructure\Dbal\TableNames;
use Nowo\DnsKitBundle\Infrastructure\Secret\SodiumDnsSecretBox;
use Nowo\DnsKitBundle\Infrastructure\Support\SymfonyDnsEventPublisher;
use Nowo\DnsKitBundle\Infrastructure\Support\UuidV7IdGenerator;
use Nowo\DnsKitBundle\Testing\FakeCloudflareApi;
use Nowo\DnsKitBundle\Testing\StaticDnsLookup;
use Nowo\OutboundUrlGuardBundle\Guard\OutboundUrlGuard;
use Nowo\TransactionDoctrine\DoctrineTransactionRunner;
use Nowo\TransactionDoctrine\WriteUnit\WriteUnit;
use Nowo\TransactionDoctrine\WriteUnit\WriteUnitPolicy;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;

/**
 * The whole kit wired by hand on a test database (SQLite or the CI matrix), with the fake Cloudflare API behind a
 * MockHttpClient (no network, no real token), a static DNS answer for the outbound guard, a sodium box with a random
 * key, recording logger / dispatcher / audit sink, and a mock clock. Two Cloudflare accounts (`ACC1`, `ACC2`) and
 * helpers to add tokens and connections.
 */
final class Harness
{
    /** Account 1 id. */
    public const ACC1 = 'a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1';

    /** Account 2 id. */
    public const ACC2 = 'b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2';

    public FakeCloudflareApi $api;

    public RecordingLogger $logger;

    public RecordingDispatcher $events;

    public RecordingAuditSink $audit;

    public MockClock $clock;

    public FixedSettings $settings;

    public GrantChecker $checker;

    public DbalConnectionStore $store;

    public DbalWriteLog $log;

    public FlakyRunner $runner;

    public DnsSecretBoxInterface $box;

    public ProviderRegistry $registry;

    public CloudflareDnsProvider $provider;

    public DnsWriteExecutor $writes;

    public ConnectionAccess $access;

    public DnsConnectionService $connections;

    public DnsZoneService $zones;

    public DnsRecordService $records;

    public SecretRotation $rotation;

    public function __construct(public Connection $connection, public ?EntityManager $entityManager = null, ?DnsSecretBoxInterface $box = null, string $dnsAnswer = '104.16.132.229', ?Backoff $backoff = null, ?WriteUnitPolicy $policy = null, ?FakeCloudflareApi $api = null)
    {
        $this->api      = $api ?? (new FakeCloudflareApi())->addAccount(self::ACC1, 'Acme')->addAccount(self::ACC2, 'Globex');
        $this->logger   = new RecordingLogger();
        $this->events   = new RecordingDispatcher();
        $this->audit    = new RecordingAuditSink();
        $this->clock    = new MockClock('2026-12-01 10:00:00', 'UTC');
        $this->settings = new FixedSettings();
        $this->checker  = new GrantChecker();
        $tables         = new TableNames();
        $this->store    = new DbalConnectionStore($connection, $tables);
        $this->log      = new DbalWriteLog($connection, $tables);
        $this->runner   = new FlakyRunner(new DbalWriteRunner(
            new WriteUnit(new ConnectionOnlyRegistry($connection), $policy ?? new WriteUnitPolicy(), null, $this->clock, $this->logger),
            DoctrineTransactionRunner::forConnection($connection, 1, $this->logger),
            $connection,
        ));
        $this->box         = $box ?? new SodiumDnsSecretBox(['k1' => random_bytes(32)], 'k1');
        $client            = new CloudflareClient(new MockHttpClient($this->api, CloudflareClient::BASE_URL), new OutboundUrlGuard(false, true, new StaticDnsLookup($dnsAnswer)), $this->settings, $backoff ?? new Backoff(false, $this->clock));
        $this->provider    = new CloudflareDnsProvider($client, $this->clock);
        $this->registry    = new ProviderRegistry([$this->provider]);
        $ids               = new UuidV7IdGenerator();
        $this->writes      = new DnsWriteExecutor($this->runner, $this->log, $this->store, new SymfonyDnsEventPublisher($this->events), $this->audit, $this->settings, $ids, $this->clock, $this->logger);
        $this->access      = new ConnectionAccess($this->store, $this->box, $this->runner, $this->clock);
        $guard             = new DnsKitGuard($this->checker, $this->checker);
        $this->connections = new DnsConnectionService($guard, $this->registry, $this->store, $this->access, $this->box, $this->runner, $this->writes, $this->settings, $ids, $this->clock);
        $this->zones       = new DnsZoneService($guard, $this->registry, $this->access, $this->writes, $this->settings, $this->clock);
        $this->records     = new DnsRecordService($guard, $this->registry, $this->access, $this->writes, $this->clock);
        $this->rotation    = new SecretRotation($this->store, $this->box, $this->runner, $this->clock);
    }

    /**
     * A harness on a fresh test database.
     */
    public static function fresh(?DnsSecretBoxInterface $box = null, string $dnsAnswer = '104.16.132.229', ?Backoff $backoff = null): self
    {
        [$connection, $manager] = TestDatabase::fresh();

        return new self($connection, $manager, $box, $dnsAnswer, $backoff);
    }

    /**
     * A second harness on another connection to the same database, sharing the fake API, the box and the host ports
     * (two workers of one host; default settings and grants).
     */
    public function twin(Connection $connection): self
    {
        return new self($connection, null, $this->box, '104.16.132.229', null, null, $this->api);
    }

    /**
     * A person's context (actor `alice` by default).
     */
    public static function ctx(string $tenant = 'acme', ?string $actor = 'alice', ?string $key = null): DnsCommandContext
    {
        return DnsCommandContext::forActor(new TenantRef($tenant), $actor !== null ? new ActorRef($actor) : null, $key !== null ? new IdempotencyKey($key) : null);
    }

    /**
     * Registers a token on the fake API and returns it.
     *
     * @param list<string> $accounts
     * @param list<string> $scopes
     */
    public function token(?string $value = null, array $accounts = [self::ACC1], array $scopes = FakeCloudflareApi::ALL_SCOPES, string $status = 'active'): DnsApiToken
    {
        $value ??= Tokens::random();
        $this->api->addToken($value, $accounts, $scopes, $status);

        return new DnsApiToken($value);
    }

    /**
     * Adds a connection for the tenant (a new token on account 1 unless given) and returns its id.
     */
    public function connect(string $tenant = 'acme', string $label = 'Main', ?DnsApiToken $token = null): string
    {
        return $this->connections->add(self::ctx($tenant), new ConnectionLabel($label), $token ?? $this->token())->id->value;
    }
}
