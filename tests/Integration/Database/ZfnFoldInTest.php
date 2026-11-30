<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Tests\Integration\Database;

use LogicException;
use Nowo\DnsKitBundle\Application\DnsWriteExecutor;
use Nowo\DnsKitBundle\Domain\Dto\ConnectionView;
use Nowo\DnsKitBundle\Domain\Dto\RecordInput;
use Nowo\DnsKitBundle\Domain\Dto\ZoneDeletion;
use Nowo\DnsKitBundle\Domain\Enum\ConnectionStatus;
use Nowo\DnsKitBundle\Domain\Enum\DnsAction;
use Nowo\DnsKitBundle\Domain\Enum\DnsScope;
use Nowo\DnsKitBundle\Domain\Enum\RecordType;
use Nowo\DnsKitBundle\Domain\Exception\DnsKitException;
use Nowo\DnsKitBundle\Domain\Exception\DnsValidationException;
use Nowo\DnsKitBundle\Domain\Exception\StaleDnsRecordException;
use Nowo\DnsKitBundle\Domain\Settings\DnsKitSettings;
use Nowo\DnsKitBundle\Domain\Value\ConnectionId;
use Nowo\DnsKitBundle\Domain\Value\ConnectionLabel;
use Nowo\DnsKitBundle\Domain\Value\ProviderZoneId;
use Nowo\DnsKitBundle\Domain\Value\RecordContent;
use Nowo\DnsKitBundle\Domain\Value\RecordName;
use Nowo\DnsKitBundle\Domain\Value\SecretContext;
use Nowo\DnsKitBundle\Domain\Value\TenantRef;
use Nowo\DnsKitBundle\Domain\Value\Ttl;
use Nowo\DnsKitBundle\Domain\Value\ZoneName;
use Nowo\DnsKitBundle\Infrastructure\Secret\SodiumDnsSecretBox;
use Nowo\DnsKitBundle\Tests\Support\Harness;
use Nowo\TransactionContract\ConcurrencyConflict;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Throwable;

use function count;
use function random_bytes;

/**
 * The fixes of the immediate audit ZFN (0.1.0): the takeover window and the lost reservation (L1), version bumps of
 * status / scope / check updates (L2), the fail-closed emptiness guard of a zone delete (L3), and relabel / remove
 * refused inside a host transaction (L4).
 */
final class ZfnFoldInTest extends TestCase
{
    private Harness $h;

    private ConnectionId $conn;

    protected function setUp(): void
    {
        $this->h    = Harness::fresh();
        $this->conn = new ConnectionId($this->h->connect());
    }

    protected function tearDown(): void
    {
        if ($this->h->connection->isTransactionActive()) {
            $this->h->connection->rollBack();
        }
        $this->h->connection->close();
    }

    #[Test]
    public function theTakeoverWindowCoversTheLongestWrite(): void
    {
        self::assertSame(300, DnsWriteExecutor::staleSeconds(new DnsKitSettings(maxDuration: 20, retries: 0, maxBackoffSeconds: 0)));
        // Defaults: 3 calls x (3 x 20 s + 2 x 60 s) + 60 s.
        self::assertSame(600, DnsWriteExecutor::staleSeconds(new DnsKitSettings()));
        self::assertSame(3 * (6 * 120 + 5 * 300) + 60, DnsWriteExecutor::staleSeconds(new DnsKitSettings(maxDuration: 120, retries: 5, maxBackoffSeconds: 300)));
    }

    #[Test]
    public function aWriteWhoseReservationWasTakenOverPublishesNothing(): void
    {
        $zone   = new ProviderZoneId($this->h->api->addZone(Harness::ACC1, 'example.com'));
        $ctx    = Harness::ctx('acme', 'alice', 'dialog-zfn-l1');
        $input  = new RecordInput(new RecordName('www.example.com'), RecordContent::of(RecordType::A, '192.0.2.1'), new Ttl(1), false);
        $record = $this->h->access->load($ctx, $this->conn);
        $hash   = DnsWriteExecutor::requestHash(['record_created', $this->conn->value, $zone->value, 'A', 'www.example.com', '192.0.2.1', 1, false, null, null]);

        // The first request reserved the key and is still calling the provider...
        $first = $this->h->writes->begin($ctx, $record, DnsAction::RecordCreated, RecordType::A, $zone, null, $hash);
        self::assertTrue($first->reserved);
        // ...a retry inside the window waits its turn (no provider call)...
        try {
            $this->h->records->create($ctx, $this->conn, $zone, $input);
            self::fail('in progress');
        } catch (Throwable $e) {
            self::assertSame('DNS_015', $e instanceof DnsKitException ? $e->errorCode() : $e::class);
        }
        // ...only after the whole window does a retry take the reservation over and do the write.
        $this->h->clock->sleep(DnsWriteExecutor::staleSeconds($this->h->settings->settings()) + 1);
        $events = count($this->h->events->events);
        $second = $this->h->records->create($ctx, $this->conn, $zone, $input);
        self::assertFalse($second->replayed);
        self::assertCount($events + 1, $this->h->events->events);
        $audits = count($this->h->audit->entries);

        // The first request finally returns: its bookkeeping finds the reservation gone, answers CONFLICT_002 and
        // publishes nothing (the second request reported the write).
        try {
            $this->h->writes->succeed($first, $zone, $second->recordId, null);
            self::fail('taken over');
        } catch (ConcurrencyConflict $e) {
            self::assertTrue($e->committed);
        }
        self::assertCount($events + 1, $this->h->events->events);
        self::assertCount($audits, $this->h->audit->entries);
        self::assertTrue($this->h->records->create($ctx, $this->conn, $zone, $input)->replayed, 'the second outcome is the stored one');

        // A failure of the first request after the takeover changes nothing either (logged).
        $this->h->writes->fail($first, new DnsValidationException('provider_refused'));
        self::assertSame('DNS kit write reservation was taken over by another request.', $this->h->logger->records[count($this->h->logger->records) - 1]['message']);
    }

    #[Test]
    public function statusAndScopeChangesBumpTheVersion(): void
    {
        $tenant = new TenantRef('acme');
        $read   = $this->h->access->load(Harness::ctx(), $this->conn);
        self::assertSame(1, $read->version);
        // A concurrent write got a 401 after our read.
        $this->h->runner->write(fn () => $this->h->store->markInvalid($tenant, $this->conn, $this->h->clock->now()));
        try {
            $this->h->connections->relabel(Harness::ctx(), $this->conn, new ConnectionLabel('Renamed'), 1);
            self::fail('stale');
        } catch (StaleDnsRecordException) {
        }
        self::assertFalse($this->h->runner->write(fn (): bool => $this->h->store->update($read->withLabel(new ConnectionLabel('Renamed'), null, $this->h->clock->now()), 1)), 'an old snapshot cannot revive the connection');
        $now = $this->h->access->load(Harness::ctx(), $this->conn);
        self::assertSame([ConnectionStatus::Invalid, 2], [$now->status, $now->version]);

        $this->h->runner->write(fn () => $this->h->store->markScopeMissing($tenant, $this->conn, DnsScope::DnsEdit, $this->h->clock->now()));
        self::assertSame(3, $this->h->access->load(Harness::ctx(), $this->conn)->version);
        $this->h->clock->sleep(60);
        self::assertSame(4, $this->h->connections->recheck(Harness::ctx(), $this->conn)->version);

        // A rotation that read the row before a status change skips it.
        $new      = new SodiumDnsSecretBox(['k9' => random_bytes(32)], 'k9');
        $snapshot = $this->h->access->load(Harness::ctx(), $this->conn);
        $this->h->runner->write(fn () => $this->h->store->markInvalid($tenant, $this->conn, $this->h->clock->now()));
        self::assertFalse($this->h->runner->write(fn (): bool => $this->h->store->update($snapshot->withSealed($new->seal('x_resealed_token_0123456789', new SecretContext($tenant, $this->conn)), $this->h->clock->now()), $snapshot->version)));
    }

    #[Test]
    public function aZoneWithOnlyUnmanagedRecordsIsNotEmpty(): void
    {
        $zone = new ProviderZoneId($this->h->api->addZone(Harness::ACC1, 'example.com'));
        $this->h->api->addRecord($zone->value, ['type' => 'NS', 'name' => 'sub.example.com', 'content' => 'ns1.example.net']);
        $this->h->api->addRecord($zone->value, ['type' => 'HTTPS', 'name' => 'example.com', 'data' => ['priority' => 1]]);
        $this->h->settings->settings = DnsKitSettings::fromArray(['zone_delete.require_no_records' => 'not-a-bool']);
        try {
            $this->h->zones->delete(Harness::ctx(), $this->conn, $zone, new ZoneDeletion(new ZoneName('example.com')));
            self::fail('not empty');
        } catch (DnsValidationException $e) {
            self::assertSame('zone_not_empty', $e->reason);
        }
        self::assertCount(1, $this->h->api->zones(), 'nothing deleted');
        self::assertSame(2, $this->h->records->listLive(Harness::ctx(), $this->conn, $zone)->total);
    }

    #[Test]
    public function relabelAndRemoveNeverRunInsideAHostTransaction(): void
    {
        $this->h->connection->beginTransaction();
        foreach ([
            fn (): ConnectionView => $this->h->connections->relabel(Harness::ctx(), $this->conn, new ConnectionLabel('X'), 1),
            fn () => $this->h->connections->remove(Harness::ctx(), $this->conn, 1),
        ] as $call) {
            try {
                $call();
                self::fail('refused');
            } catch (LogicException $e) {
                self::assertStringContainsString('open database transaction', $e->getMessage());
            }
        }
        self::assertCount(1, $this->h->events->events, 'only the add event');
    }
}
