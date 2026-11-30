<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Tests\Integration\Database;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Nowo\DnsKitBundle\Domain\Dto\RecordInput;
use Nowo\DnsKitBundle\Domain\Dto\RecordPatch;
use Nowo\DnsKitBundle\Domain\Dto\RecordWriteResult;
use Nowo\DnsKitBundle\Domain\Dto\ZoneDeletion;
use Nowo\DnsKitBundle\Domain\Dto\ZoneWriteResult;
use Nowo\DnsKitBundle\Domain\Enum\ConnectionStatus;
use Nowo\DnsKitBundle\Domain\Enum\DnsAction;
use Nowo\DnsKitBundle\Domain\Enum\DnsScope;
use Nowo\DnsKitBundle\Domain\Enum\RecordType;
use Nowo\DnsKitBundle\Domain\Enum\WriteOutcome;
use Nowo\DnsKitBundle\Domain\Event\DnsEvent;
use Nowo\DnsKitBundle\Domain\Exception\DnsAlreadyExistsException;
use Nowo\DnsKitBundle\Domain\Exception\DnsLimitExceededException;
use Nowo\DnsKitBundle\Domain\Exception\DnsProviderUnavailableException;
use Nowo\DnsKitBundle\Domain\Exception\DnsSecretUnsealException;
use Nowo\DnsKitBundle\Domain\Model\WriteLogEntry;
use Nowo\DnsKitBundle\Domain\Value\ConnectionId;
use Nowo\DnsKitBundle\Domain\Value\IdempotencyKey;
use Nowo\DnsKitBundle\Domain\Value\ProviderZoneId;
use Nowo\DnsKitBundle\Domain\Value\RecordContent;
use Nowo\DnsKitBundle\Domain\Value\RecordName;
use Nowo\DnsKitBundle\Domain\Value\SealedSecret;
use Nowo\DnsKitBundle\Domain\Value\TenantRef;
use Nowo\DnsKitBundle\Domain\Value\Ttl;
use Nowo\DnsKitBundle\Domain\Value\ZoneName;
use Nowo\DnsKitBundle\Infrastructure\Dbal\TableNames;
use Nowo\DnsKitBundle\Testing\FakeCloudflareApi;
use Nowo\DnsKitBundle\Tests\Support\Harness;
use Nowo\DnsKitBundle\Tests\Support\TestDatabase;
use Nowo\TransactionContract\ConcurrencyConflict;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Response\MockResponse;
use Throwable;

use function array_values;
use function count;
use function end;
use function json_encode;

/**
 * The bookkeeping units after a provider call (contract sections 10 and 11; risk R4): a lock conflict after the
 * provider changed answers CONFLICT_002 while the event still goes out with `snapshotSynced: false`; a conflict while
 * recording a failure never hides the provider failure; the DBAL stores' edge cases.
 */
final class BookkeepingTest extends TestCase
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
        $this->h->connection->close();
    }

    #[Test]
    public function everyWriteAnswersConflict002WhenItsBookkeepingCannotCommit(): void
    {
        $zone   = $this->h->zones->create(Harness::ctx(), $this->conn, new ZoneName('example.com'))->zoneId;
        $record = $this->h->records->create(Harness::ctx(), $this->conn, $zone, new RecordInput(new RecordName('a.example.com'), RecordContent::of(RecordType::TXT, 'x'), new Ttl(1)))->recordId;
        $calls  = [
            fn (): ZoneWriteResult => $this->h->zones->create(Harness::ctx(), $this->conn, new ZoneName('example.org')),
            fn (): RecordWriteResult => $this->h->records->create(Harness::ctx(), $this->conn, $zone, new RecordInput(new RecordName('b.example.com'), RecordContent::of(RecordType::TXT, 'y'), new Ttl(1))),
            fn (): RecordWriteResult => $this->h->records->update(Harness::ctx(), $this->conn, $zone, $record, new RecordPatch(ttl: new Ttl(300))),
            fn (): RecordWriteResult => $this->h->records->delete(Harness::ctx(), $this->conn, $zone, $record),
            fn (): ZoneWriteResult => $this->h->zones->delete(Harness::ctx(), $this->conn, $zone, new ZoneDeletion(new ZoneName('example.com'))),
        ];
        foreach ($calls as $call) {
            $this->h->runner->failNext(1);
            try {
                $call();
                self::fail('CONFLICT_002');
            } catch (ConcurrencyConflict $e) {
                self::assertTrue($e->committed);
                self::assertNull($e->retryAfterSeconds());
            }
            $event = end($this->h->events->events);
            self::assertInstanceOf(DnsEvent::class, $event);
            self::assertFalse($event->auditFields()['snapshot_synced']);
        }
        $zones = $this->h->api->zones();
        self::assertCount(1, $zones, 'the provider changes all happened: example.org created, example.com deleted');
        self::assertSame('example.org', array_values($zones)[0]['name']);
    }

    #[Test]
    public function aConflictWhileRecordingAFailureKeepsTheProviderFailure(): void
    {
        $this->h->api->queue(new MockResponse('', ['http_code' => 500]));
        $this->h->runner->failNext(1);
        try {
            $this->h->zones->create(Harness::ctx(), $this->conn, new ZoneName('example.com'));
            self::fail('provider failure');
        } catch (DnsProviderUnavailableException) {
        }
        self::assertSame('DNS kit could not record a failed provider write (lock conflict).', $this->h->logger->records[count($this->h->logger->records) - 1]['message']);
    }

    #[Test]
    public function aConflictWhileMarkingABadTokenKeepsTheUnsealFailure(): void
    {
        $this->h->connection->executeStatement('UPDATE ' . (new TableNames())->connection() . ' SET token_sealed = ?', [(new SealedSecret('k1', 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA'))->envelope()]);
        $this->h->runner->failNext(1);
        try {
            $this->h->zones->listLive(Harness::ctx(), $this->conn);
            self::fail('unseal');
        } catch (DnsSecretUnsealException) {
        }
        self::assertSame(ConnectionStatus::Active, $this->h->access->load(Harness::ctx(), $this->conn)->status, 'marked on the next open');
    }

    #[Test]
    public function anAlreadyExistingRecordThatDiffersIsAConflict(): void
    {
        $zone = new ProviderZoneId($this->h->api->addZone(Harness::ACC1, 'example.com'));
        $this->h->api->addRecord($zone->value, ['type' => 'A', 'name' => 'www.example.com', 'content' => '192.0.2.9', 'proxied' => false]);
        $this->h->api->queue(
            new MockResponse((string) json_encode(['success' => true, 'errors' => [], 'result' => $this->h->api->zones()[$zone->value]]), ['http_code' => 200]),
            FakeCloudflareApi::error(400, 81057),
        );
        $this->expectException(DnsAlreadyExistsException::class);
        $this->h->records->create(Harness::ctx(), $this->conn, $zone, new RecordInput(new RecordName('www.example.com'), RecordContent::of(RecordType::A, '192.0.2.1'), new Ttl(1), false));
    }

    #[Test]
    public function theStoresEdgeCases(): void
    {
        $tenant = new TenantRef('acme');
        $record = $this->h->access->load(Harness::ctx(), $this->conn);
        // Every slot taken: the store refuses even when the service's pre-check was passed.
        $thrown = null;

        try {
            $this->h->runner->write(fn () => $this->h->store->insert($record, 1));
        } catch (Throwable $e) {
            $thrown = $e;
        }
        self::assertInstanceOf(DnsLimitExceededException::class, $thrown);
        $missing = new ConnectionId('01936f2a-0000-7000-8000-0000000000ff');
        $this->h->store->markScopeMissing($tenant, $missing, DnsScope::DnsEdit, $this->h->clock->now());
        self::assertNull($this->h->store->lock($tenant, $missing));
        self::assertSame([], $this->h->store->sealedWithOtherKey('k9', $this->conn->value, 10));
        self::assertCount(1, $this->h->store->sealedWithOtherKey('k9', null, 10));

        // A concurrent writer took slot 1 between our read and our insert (simulated by a trigger): the next slot.
        if (!TestDatabase::isServer()) {
            $table = (new TableNames())->connection();
            $this->h->connection->executeStatement('CREATE TRIGGER t_slot BEFORE INSERT ON ' . $table . " WHEN NEW.slot = 2 AND NEW.label_key = 'racer' BEGIN SELECT RAISE(ABORT, 'UNIQUE constraint failed: " . $table . '.tenant_id, ' . $table . ".slot'); END");
            $this->h->connect('acme', 'Racer');
            self::assertSame(3, TestDatabase::int($this->h->connection->fetchOne('SELECT slot FROM ' . $table . " WHERE label_key = 'racer'")));
        }

        // The write log: a stale pending reservation is taken over; a key-less duplicate id is not a reservation.
        $key   = new IdempotencyKey('dialog-stale-1');
        $now   = $this->h->clock->now();
        $entry = new WriteLogEntry('01936f2a-0000-7000-8000-000000000101', $tenant, $this->conn, DnsAction::ZoneCreated, null, null, null, $key, 'h1', WriteOutcome::Pending, null, null, null, $now->modify('-1 hour'));
        self::assertNull($this->h->runner->write(fn (): ?\Nowo\DnsKitBundle\Domain\Model\WriteLogEntry => $this->h->log->reserve($entry, $now)));
        $mine = new WriteLogEntry('01936f2a-0000-7000-8000-000000000102', $tenant, $this->conn, DnsAction::ZoneCreated, null, null, null, $key, 'h1', WriteOutcome::Pending, null, null, null, $now);
        self::assertNull($this->h->runner->write(fn (): ?\Nowo\DnsKitBundle\Domain\Model\WriteLogEntry => $this->h->log->reserve($mine, $now->modify('-10 minutes'))), 'taken over');
        self::assertSame('01936f2a-0000-7000-8000-000000000102', $this->h->log->findByKey($tenant, $key)?->id);
        self::assertNull($this->h->log->findByKey(new TenantRef('ACME'), $key));
        $this->expectException(UniqueConstraintViolationException::class);
        $this->h->runner->write(fn (): ?\Nowo\DnsKitBundle\Domain\Model\WriteLogEntry => $this->h->log->reserve(new WriteLogEntry($mine->id, $tenant, $this->conn, DnsAction::ZoneCreated, null, null, null, null, null, WriteOutcome::Pending, null, null, null, $now), $now));
    }
}
