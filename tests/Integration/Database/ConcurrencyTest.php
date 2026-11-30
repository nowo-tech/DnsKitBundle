<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Tests\Integration\Database;

use Doctrine\DBAL\Connection;
use Nowo\DnsKitBundle\Domain\Dto\RecordInput;
use Nowo\DnsKitBundle\Domain\Enum\RecordType;
use Nowo\DnsKitBundle\Domain\Event\DnsRecordCreated;
use Nowo\DnsKitBundle\Domain\Exception\DnsLimitExceededException;
use Nowo\DnsKitBundle\Domain\Exception\DnsValidationException;
use Nowo\DnsKitBundle\Domain\Exception\DnsWriteInProgressException;
use Nowo\DnsKitBundle\Domain\Exception\StaleDnsRecordException;
use Nowo\DnsKitBundle\Domain\Settings\DnsKitSettings;
use Nowo\DnsKitBundle\Domain\Value\ConnectionId;
use Nowo\DnsKitBundle\Domain\Value\ConnectionLabel;
use Nowo\DnsKitBundle\Domain\Value\ProviderZoneId;
use Nowo\DnsKitBundle\Domain\Value\RecordContent;
use Nowo\DnsKitBundle\Domain\Value\RecordName;
use Nowo\DnsKitBundle\Domain\Value\TenantRef;
use Nowo\DnsKitBundle\Domain\Value\Ttl;
use Nowo\DnsKitBundle\Domain\Value\ZoneName;
use Nowo\DnsKitBundle\Infrastructure\Dbal\TableNames;
use Nowo\DnsKitBundle\Tests\Support\Harness;
use Nowo\DnsKitBundle\Tests\Support\TestDatabase;
use Nowo\TransactionContract\ConcurrencyConflict;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function count;
use function mb_strtolower;

/**
 * Two-connection races on a real database (REQ-RUNTIME-003, contract section 10; skipped on SQLite, run by the CI
 * "Databases" job on MySQL 8.4, MariaDB 11.4 and PostgreSQL 17). Connection A holds a lock or an uncommitted row; the
 * kit on connection B (short lock wait) must answer CONFLICT_001 without a provider call, or CONFLICT_002 when the
 * provider already changed, and the data must hold no duplicate, no lost update, and the connections stay usable.
 */
final class ConcurrencyTest extends TestCase
{
    private Harness $a;

    private Harness $b;

    private Connection $other;

    protected function setUp(): void
    {
        if (!TestDatabase::isServer()) {
            self::markTestSkipped('Two-connection races need a database server (NOWO_TEST_DATABASE_URL).');
        }
        $this->a     = Harness::fresh();
        $this->other = TestDatabase::connection();
        TestDatabase::shortLockWait($this->other);
        $this->b = $this->a->twin($this->other);
    }

    protected function tearDown(): void
    {
        if (isset($this->a)) {
            if ($this->a->connection->isTransactionActive()) {
                $this->a->connection->rollBack();
            }
            $this->a->connection->close();
            $this->other->close();
        }
    }

    #[Test]
    public function twoAddsWithTheSameLabelNeverDuplicate(): void
    {
        $tokenB = $this->a->token();
        // A checked its token and is inside its insert unit (uncommitted row).
        $this->a->connection->beginTransaction();
        $this->rawConnection('01936f2a-0000-7000-8000-00000000000a', 'Main', 1);
        try {
            $this->b->connections->add(Harness::ctx(), new ConnectionLabel('main'), $tokenB);
            self::fail('B must wait for A');
        } catch (ConcurrencyConflict $e) {
            self::assertFalse($e->committed);
        }
        $this->a->connection->commit();
        try {
            $this->b->connections->add(Harness::ctx(), new ConnectionLabel('main'), $tokenB);
            self::fail('duplicate');
        } catch (DnsValidationException $e) {
            self::assertSame('label_duplicate', $e->reason);
        }
        self::assertSame(1, $this->rows('dns_connection'));
    }

    #[Test]
    public function theTenantCapHoldsUnderConcurrentAdds(): void
    {
        $this->a->settings->settings = new DnsKitSettings(maxConnectionsPerTenant: 1);
        $this->b->settings->settings = new DnsKitSettings(maxConnectionsPerTenant: 1);
        $this->a->connection->beginTransaction();
        $this->rawConnection('01936f2a-0000-7000-8000-00000000000b', 'First', 1);
        try {
            $this->b->connect('acme', 'Second');
            self::fail('B must wait for the slot');
        } catch (ConcurrencyConflict) {
        }
        $this->a->connection->commit();
        try {
            $this->b->connect('acme', 'Second');
            self::fail('cap');
        } catch (DnsLimitExceededException) {
        }
        self::assertSame(1, $this->rows('dns_connection'));
    }

    #[Test]
    public function aRacingIdempotencyKeyNeverCallsTheProviderTwice(): void
    {
        $conn = new ConnectionId($this->a->connect());
        $ctx  = Harness::ctx('acme', 'alice', 'dialog-race-1');
        // A reserved the key and has not committed (its provider call is running).
        $this->a->connection->beginTransaction();
        $this->a->connection->insert((new TableNames())->writeLog(), ['id' => '01936f2a-0000-7000-8000-000000000001', 'tenant_id' => 'acme', 'connection_id' => $conn->value, 'action' => 'zone_created', 'idempotency_key' => 'dialog-race-1', 'request_hash' => 'x', 'outcome' => 'pending', 'occurred_at' => '2026-12-01 10:00:00']);
        $calls = count($this->a->api->requests);
        try {
            $this->b->zones->create($ctx, $conn, new ZoneName('example.com'));
            self::fail('B must wait for the reservation');
        } catch (ConcurrencyConflict $e) {
            self::assertFalse($e->committed);
        }
        $this->a->connection->commit();
        try {
            $this->b->zones->create($ctx, $conn, new ZoneName('example.com'));
            self::fail('another request holds the key');
        } catch (DnsValidationException $e) {
            self::assertSame('idempotency_key_reused', $e->reason);
        }
        self::assertCount($calls, $this->a->api->requests, 'no provider call');
    }

    #[Test]
    public function aPendingReservationAnswersInProgress(): void
    {
        $conn = new ConnectionId($this->a->connect());
        $ctx  = Harness::ctx('acme', 'alice', 'dialog-race-2');
        $this->a->zones->create($ctx, $conn, new ZoneName('example.com'));
        $this->a->connection->executeStatement('UPDATE ' . (new TableNames())->writeLog() . " SET outcome = 'pending'");
        $this->expectException(DnsWriteInProgressException::class);
        $this->b->zones->create($ctx, $conn, new ZoneName('example.com'));
    }

    #[Test]
    public function aProviderWriteUnderAHeldConnectionLockAnswersConflict002(): void
    {
        $conn = new ConnectionId($this->a->connect());
        $zone = new ProviderZoneId($this->a->api->addZone(Harness::ACC1, 'example.com'));
        // A holds the per-connection lock (a removal or another write's bookkeeping in progress).
        $this->a->connection->beginTransaction();
        $this->a->store->lock(new TenantRef('acme'), $conn);
        try {
            $this->b->records->create(Harness::ctx(), $conn, $zone, new RecordInput(new RecordName('www.example.com'), RecordContent::of(RecordType::A, '192.0.2.7'), new Ttl(1), false));
            self::fail('B cannot record the write');
        } catch (ConcurrencyConflict $e) {
            self::assertTrue($e->committed, 'CONFLICT_002: the provider already changed');
        }
        $this->a->connection->rollBack();
        self::assertCount(1, $this->a->api->records($zone->value), 'the provider changed exactly once');
        $event = $this->b->events->events[0];
        self::assertInstanceOf(DnsRecordCreated::class, $event);
        self::assertFalse($event->snapshotSynced);
        // Both connections are still usable.
        self::assertCount(1, $this->b->connections->list(Harness::ctx()));
        self::assertCount(1, $this->a->connections->list(Harness::ctx()));
    }

    #[Test]
    public function aRelabelRacingAnotherEditIsStaleNotLost(): void
    {
        $conn = new ConnectionId($this->a->connect());
        // A is inside its relabel unit (uncommitted UPDATE under the version).
        $this->a->connection->beginTransaction();
        $this->a->connection->executeStatement('UPDATE ' . (new TableNames())->connection() . " SET label = 'From A', label_key = 'from a', version = 2 WHERE id = ? AND version = 1", [$conn->value]);
        try {
            $this->b->connections->relabel(Harness::ctx(), $conn, new ConnectionLabel('From B'), 1);
            self::fail('B must wait');
        } catch (ConcurrencyConflict) {
        }
        $this->a->connection->commit();
        try {
            $this->b->connections->relabel(Harness::ctx(), $conn, new ConnectionLabel('From B'), 1);
            self::fail('stale');
        } catch (StaleDnsRecordException) {
        }
        self::assertSame('From A', $this->b->connections->list(Harness::ctx())[0]->label);
    }

    private function rawConnection(string $id, string $label, int $slot): void
    {
        $this->a->connection->insert((new TableNames())->connection(), [
            'id'           => $id, 'tenant_id' => 'acme', 'provider' => 'cloudflare', 'label' => $label, 'label_key' => mb_strtolower($label), 'slot' => $slot,
            'token_sealed' => 'v1.k1.AAAA', 'token_key_id' => 'k1', 'token_last4' => 'abcd', 'token_status' => 'active', 'scopes' => '{}', 'accounts' => '[]',
            'status'       => 'active', 'created_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-01 10:00:00', 'version' => 1,
        ]);
    }

    private function rows(string $table): int
    {
        return TestDatabase::int($this->other->fetchOne('SELECT COUNT(*) FROM nowo_' . $table));
    }
}
