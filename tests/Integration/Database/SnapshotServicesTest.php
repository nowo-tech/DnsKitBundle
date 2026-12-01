<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Tests\Integration\Database;

use DateTimeImmutable;
use Doctrine\DBAL\ParameterType;
use Nowo\DnsKitBundle\Application\DnsConnectionService;
use Nowo\DnsKitBundle\Application\DnsKitGuard;
use Nowo\DnsKitBundle\Bridge\Messenger\PurgeDnsConnection;
use Nowo\DnsKitBundle\Bridge\Messenger\PurgeDnsConnectionHandler;
use Nowo\DnsKitBundle\Domain\Dto\RecordFilter;
use Nowo\DnsKitBundle\Domain\Dto\RecordInput;
use Nowo\DnsKitBundle\Domain\Dto\RecordPatch;
use Nowo\DnsKitBundle\Domain\Dto\SnapshotPage;
use Nowo\DnsKitBundle\Domain\Dto\ZoneDeletion;
use Nowo\DnsKitBundle\Domain\Dto\ZoneFilter;
use Nowo\DnsKitBundle\Domain\Dto\ZoneSnapshotView;
use Nowo\DnsKitBundle\Domain\Enum\ConnectionStatus;
use Nowo\DnsKitBundle\Domain\Enum\DnsAction;
use Nowo\DnsKitBundle\Domain\Enum\EnrichmentGap;
use Nowo\DnsKitBundle\Domain\Enum\RecordType;
use Nowo\DnsKitBundle\Domain\Enum\ZoneStatus;
use Nowo\DnsKitBundle\Domain\Event\DnsConnectionRemoved;
use Nowo\DnsKitBundle\Domain\Event\DnsZoneDeleted;
use Nowo\DnsKitBundle\Domain\Exception\DnsNotFoundException;
use Nowo\DnsKitBundle\Domain\Exception\StaleDnsRecordException;
use Nowo\DnsKitBundle\Domain\Port\DnsDataEraserInterface;
use Nowo\DnsKitBundle\Domain\Value\ConnectionId;
use Nowo\DnsKitBundle\Domain\Value\ProviderRecordId;
use Nowo\DnsKitBundle\Domain\Value\ProviderZoneId;
use Nowo\DnsKitBundle\Domain\Value\RecordContent;
use Nowo\DnsKitBundle\Domain\Value\RecordName;
use Nowo\DnsKitBundle\Domain\Value\TenantRef;
use Nowo\DnsKitBundle\Domain\Value\Ttl;
use Nowo\DnsKitBundle\Domain\Value\ZoneName;
use Nowo\DnsKitBundle\Domain\Value\ZoneSnapshotId;
use Nowo\DnsKitBundle\Infrastructure\Dbal\DbalDataEraser;
use Nowo\DnsKitBundle\Infrastructure\Dbal\TableNames;
use Nowo\DnsKitBundle\Infrastructure\Support\DeferredDnsConnectionPurgeQueue;
use Nowo\DnsKitBundle\Infrastructure\Support\UuidV7IdGenerator;
use Nowo\DnsKitBundle\Tests\Support\Harness;
use Nowo\DnsKitBundle\Tests\Support\TestDatabase;
use Nowo\TransactionContract\ConcurrencyConflict;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function array_map;
use function count;

/**
 * The snapshot around the write services and the operator tools (contract sections 9.3, 10, 11): local writes
 * stamping rows, `expectedVersion` checks before any provider call, tombstones with their record count, the reader's
 * filters and tenant scoping, chunked connection removal and its resumption, tombstone purge and tenant erasure.
 */
final class SnapshotServicesTest extends TestCase
{
    private Harness $h;

    private ConnectionId $conn;

    private TableNames $tables;

    protected function setUp(): void
    {
        $this->h      = Harness::withSnapshot();
        $this->conn   = new ConnectionId($this->h->connect());
        $this->tables = new TableNames();
    }

    protected function tearDown(): void
    {
        $this->h->connection->close();
    }

    #[Test]
    public function writesStampTheSnapshotAndVersionsStopStaleForms(): void
    {
        $tenant = new TenantRef('acme');
        $zoneId = $this->h->zones->create(Harness::ctx(), $this->conn, new ZoneName('example.com'))->zoneId;
        self::assertSame(1, $this->h->snapshot->zoneVersion($tenant, $this->conn, $zoneId));
        self::assertSame([['acme', $this->conn->value, 'write']], $this->h->queue->sent, 'a write requests its follow-up refresh');

        $input   = new RecordInput(new RecordName('www.example.com'), RecordContent::of(RecordType::A, '192.0.2.1'), new Ttl(300), false);
        $created = $this->h->records->create(Harness::ctx(), $this->conn, $zoneId, $input);
        $record  = $created->recordId;
        self::assertSame(1, $this->h->snapshot->recordVersion($tenant, $this->conn, $zoneId, $record));
        self::assertSame(2, $this->h->snapshot->zoneVersion($tenant, $this->conn, $zoneId), 'a record write marks its zone');

        try {
            $this->h->records->update(Harness::ctx(), $this->conn, $zoneId, $record, new RecordPatch(ttl: new Ttl(600)), 7);
            self::fail('stale');
        } catch (StaleDnsRecordException) {
        }
        $calls = count($this->h->api->requests);
        $this->h->records->update(Harness::ctx(), $this->conn, $zoneId, $record, new RecordPatch(ttl: new Ttl(600)), 1);
        self::assertGreaterThan($calls, count($this->h->api->requests));
        self::assertSame(2, $this->h->snapshot->recordVersion($tenant, $this->conn, $zoneId, $record));
        $view = $this->h->reader->zones(Harness::ctx())->items[0];
        self::assertSame(600, $this->h->reader->records(Harness::ctx(), $view->id)->items[0]->ttl);

        try {
            $this->h->records->delete(Harness::ctx(), $this->conn, $zoneId, $record, 1);
            self::fail('stale');
        } catch (StaleDnsRecordException) {
        }
        $this->h->records->delete(Harness::ctx(), $this->conn, $zoneId, $record, 2);
        self::assertNull($this->h->snapshot->recordVersion($tenant, $this->conn, $zoneId, $record));
        $this->h->records->create(Harness::ctx(), $this->conn, $zoneId, $input);

        try {
            $this->h->zones->delete(Harness::ctx(), $this->conn, $zoneId, new ZoneDeletion(new ZoneName('example.com')), 1);
            self::fail('stale');
        } catch (StaleDnsRecordException) {
        }
        $version = $this->h->snapshot->zoneVersion($tenant, $this->conn, $zoneId);
        $this->h->zones->delete(Harness::ctx(), $this->conn, $zoneId, new ZoneDeletion(new ZoneName('example.com')), $version);
        $deleted = $this->h->events->ofClass(DnsZoneDeleted::class);
        self::assertSame(1, $deleted[0]->recordCountAtDeletion);
        self::assertNull($this->h->snapshot->zoneVersion($tenant, $this->conn, $zoneId), 'a tombstone takes no version check');
        self::assertNull($this->h->snapshot->recordVersion($tenant, $this->conn, $zoneId, $record));
        self::assertSame(1, $this->h->reader->zones(Harness::ctx(), new ZoneFilter(includeDeleted: true))->items[0]->recordCount);

        // A write in a zone the snapshot does not hold (yet) changes nothing there.
        $other = $this->h->api->addZone(Harness::ACC1, 'example.net');
        $this->h->records->create(Harness::ctx(), $this->conn, new ProviderZoneId($other), new RecordInput(new RecordName('example.net'), RecordContent::of(RecordType::TXT, 'x'), new Ttl(1)));
        $this->h->records->delete(Harness::ctx(), $this->conn, new ProviderZoneId($other), new ProviderRecordId((string) array_key_first($this->h->api->records($other))));
        self::assertNull($this->h->snapshot->tombstoneZone($tenant, $this->conn, new ProviderZoneId($other), $this->h->clock->now()));
        self::assertSame(1, $this->h->reader->zones(Harness::ctx(), new ZoneFilter(includeDeleted: true))->total);
    }

    #[Test]
    public function aRowOfAnotherTenantIsNeverTakenOver(): void
    {
        $zoneId = $this->h->api->addZone(Harness::ACC1, 'example.com');
        $this->h->connection->insert($this->tables->zoneSnapshot(), [
            'id'              => '0190a000-0000-7000-8000-000000000001', 'tenant_id' => 'globex', 'connection_id' => $this->conn->value, 'provider_zone_id' => $zoneId, 'name' => 'example.com', 'name_key' => 'example.com',
            'status'          => 'active', 'paused' => 0, 'zone_type' => 'full', 'name_servers' => '[]', 'original_name_servers' => '[]', 'account_id' => Harness::ACC1, 'gaps' => '{}', 'record_count' => 0,
            'seen_generation' => 0, 'version' => 1,
        ], ['paused' => ParameterType::BOOLEAN]);
        $this->h->refresher->refreshNow(Harness::ctx(), $this->conn);
        self::assertSame(0, $this->h->reader->zones(Harness::ctx())->total, 'the refresh skips it');
        $zone = $this->h->provider->findZone($this->h->token(), new ProviderZoneId($zoneId));
        self::assertNotNull($zone);
        $this->h->runner->write(fn () => $this->h->snapshot->writeZone(new TenantRef('acme'), $this->conn, $zone, $this->h->clock->now()));
        self::assertSame(0, $this->h->reader->zones(Harness::ctx())->total, 'so does a local write');
        self::assertSame(0, $this->h->reader->zones(Harness::ctx('globex'))->total, 'and the foreign row is not shown to its tenant either: its connection is not there');
    }

    #[Test]
    public function theReaderFiltersAndScopesByTenant(): void
    {
        $active = $this->h->api->addZone(Harness::ACC1, 'shop.example');
        $this->h->api->addZone(Harness::ACC1, 'pending.example', 'pending');
        $this->h->api->addRecord($active, ['type' => 'TXT', 'name' => 'shop.example', 'content' => '100%_done!']);
        $this->h->api->addRecord($active, ['type' => 'A', 'name' => 'www.shop.example', 'content' => '192.0.2.5']);
        $this->h->refresher->refreshNow(Harness::ctx(), $this->conn);
        $other = new ConnectionId($this->h->connect('globex', 'Other'));
        $this->h->refresher->refreshNow(Harness::ctx('globex'), $other);

        self::assertSame(2, $this->h->reader->zones(Harness::ctx())->total);
        self::assertSame(['pending.example'], $this->names($this->h->reader->zones(Harness::ctx(), new ZoneFilter(status: ZoneStatus::Pending))->items));
        self::assertSame(['shop.example'], $this->names($this->h->reader->zones(Harness::ctx(), new ZoneFilter($this->conn, search: 'SHOP'))->items));
        self::assertSame(0, $this->h->reader->zones(Harness::ctx(), new ZoneFilter(search: '%'))->total, 'LIKE wildcards are escaped');
        self::assertSame(2, $this->h->reader->zones(Harness::ctx(), new ZoneFilter(expiringWithinDays: 400))->total);
        self::assertSame(0, $this->h->reader->zones(Harness::ctx(), new ZoneFilter(expiringWithinDays: 30))->total);
        self::assertSame(0, $this->h->reader->zones(Harness::ctx(), new ZoneFilter($other))->total, 'another tenant\'s connection');

        $shop = $this->h->reader->zones(Harness::ctx(), new ZoneFilter(search: 'shop'))->items[0];
        self::assertSame(1, $this->h->reader->records(Harness::ctx(), $shop->id, new RecordFilter(RecordType::A))->total);
        self::assertSame(1, $this->h->reader->records(Harness::ctx(), $shop->id, new RecordFilter(search: '100%_'))->total);
        self::assertSame(0, $this->h->reader->records(Harness::ctx(), $shop->id, new RecordFilter(search: '_x'))->total);

        $foreign = $this->h->reader->zones(Harness::ctx('globex'))->items[0];
        foreach ([fn (): ZoneSnapshotView => $this->h->reader->zone(Harness::ctx(), $foreign->id), fn (): SnapshotPage => $this->h->reader->records(Harness::ctx(), $foreign->id), fn (): ZoneSnapshotView => $this->h->reader->zone(Harness::ctx(), new ZoneSnapshotId('0190a000-0000-7000-8000-00000000000f'))] as $call) {
            try {
                $call();
                self::fail('not found');
            } catch (DnsNotFoundException) {
            }
        }
        self::assertSame([$this->conn->value], array_keys($this->h->reader->connectionStates(Harness::ctx())));

        // Rows the kit did not write are left out.
        $this->h->connection->executeStatement('UPDATE ' . $this->tables->recordSnapshot() . ' SET record_type = ? WHERE content = ?', ['NS', '192.0.2.5']);
        $this->h->connection->executeStatement('UPDATE ' . $this->tables->zoneSnapshot() . ' SET name = ? WHERE name = ?', ['not a zone!', 'pending.example']);
        $records = $this->h->reader->records(Harness::ctx(), $shop->id);
        self::assertSame([2, 1], [$records->total, count($records->items)], 'counted, not shown');
        self::assertCount(1, $this->h->reader->zones(Harness::ctx())->items);
        self::assertNull($this->h->snapshot->state(new TenantRef('acme'), new ConnectionId('0190a000-0000-7000-8000-00000000000f')));
    }

    #[Test]
    public function aRemovalMarksTheConnectionAndDefersItsChunkedPurge(): void
    {
        $this->h->api->addZone(Harness::ACC1, 'example.com');
        $this->h->refresher->refreshNow(Harness::ctx(), $this->conn);
        $tenant = new TenantRef('acme');
        $view   = $this->h->connections->list(Harness::ctx())[0];
        $this->h->connections->remove(Harness::ctx(), $this->conn, $view->version);
        self::assertSame([['acme', $this->conn->value]], $this->h->purges->sent, 'the purge is handed off, never run in the call');
        self::assertSame(ConnectionStatus::Removing, $this->h->store->find($tenant, $this->conn)?->status);
        self::assertSame([], $this->h->connections->list(Harness::ctx()), 'a removing connection is not listed');
        self::assertSame(0, $this->h->reader->zones(Harness::ctx())->total, 'hidden while removing');
        self::assertSame(1, self::rows($this->h, $this->tables->zoneSnapshot()), 'not deleted yet');
        self::assertCount(1, $this->h->events->ofClass(DnsConnectionRemoved::class));

        // A write still in flight writes no snapshot row for it; its follow-up request creates no state row.
        $this->h->refresher->followUp($tenant, $this->conn);
        self::assertSame([], $this->h->queue->sent);

        $this->h->runner->failNext(1);
        try {
            $this->h->maintenance->purgeRemovingConnections();
            self::fail('conflict');
        } catch (ConcurrencyConflict) {
        }
        self::assertSame(1, $this->h->maintenance->purgeRemovingConnections(), 'resumed');
        self::assertNull($this->h->store->find($tenant, $this->conn));
        self::assertSame(0, self::rows($this->h, $this->tables->zoneSnapshot()) + self::rows($this->h, $this->tables->refreshState()));

        try {
            $this->h->connections->remove(Harness::ctx(), $this->conn, 1);
            self::fail('gone');
        } catch (DnsNotFoundException) {
        }
    }

    #[Test]
    public function thePurgeHandlerFinishesARemoval(): void
    {
        $view = $this->h->connections->list(Harness::ctx())[0];
        $this->h->connections->remove(Harness::ctx(), $this->conn, $view->version);
        $handler = new PurgeDnsConnectionHandler($this->h->maintenance, $this->h->logger);
        self::assertNull($handler(new PurgeDnsConnection('acme', 'not-an-id')));
        self::assertTrue($this->h->logger->has('DNS kit dropped a malformed purge message.'));
        self::assertSame(1, $handler(new PurgeDnsConnection('acme', $this->conn->value)));
        self::assertNull($this->h->store->find(new TenantRef('acme'), $this->conn));
        (new DeferredDnsConnectionPurgeQueue())->enqueue(new TenantRef('acme'), $this->conn);
    }

    #[Test]
    public function aWriteLandingOnARemovingConnectionWritesNoSnapshotRow(): void
    {
        $tenant = new TenantRef('acme');
        $record = $this->h->store->find($tenant, $this->conn);
        self::assertNotNull($record);
        $ticket = $this->h->writes->begin(Harness::ctx(), $record, DnsAction::ZoneCreated, null, null, null, 'h');
        $this->h->connection->executeStatement("UPDATE nowo_dns_connection SET status = 'removing'");
        $called = false;
        $this->h->writes->succeed($ticket, new ProviderZoneId('z1'), null, null, null, static function () use (&$called): void {
            $called = true;
        });
        self::assertFalse($called);
    }

    #[Test]
    public function staleOrMissingRemovalsAreRefused(): void
    {
        $this->expectException(StaleDnsRecordException::class);
        $this->h->connections->remove(Harness::ctx(), $this->conn, 99);
    }

    #[Test]
    public function tombstonesArePurgedAfterTheirDaysAndTenantsAreErased(): void
    {
        $zone = $this->h->api->addZone(Harness::ACC1, 'old.example');
        $this->h->api->addRecord($zone, ['type' => 'A', 'name' => 'old.example', 'content' => '192.0.2.9']);
        $this->h->refresher->refreshNow(Harness::ctx(), $this->conn);
        $this->h->api->removeZone($zone);
        $this->h->clock->sleep(5);
        $this->h->refresher->refreshNow(Harness::ctx(), $this->conn);
        self::assertSame(0, $this->h->maintenance->purgeTombstones(), 'kept for 30 days');
        $this->h->clock->modify('+31 days');
        self::assertSame(2, $this->h->maintenance->purgeTombstones());
        self::assertSame(0, $this->rows($this->h, $this->tables->zoneSnapshot()));

        $this->h->api->addZone(Harness::ACC1, 'kept.example');
        $other = new ConnectionId($this->h->connect('globex', 'Other'));
        $this->h->refresher->refreshNow(Harness::ctx(), $this->conn);
        $this->h->refresher->refreshNow(Harness::ctx('globex'), $other);
        $this->h->zones->create(Harness::ctx(), $this->conn, new ZoneName('new.example'));
        self::assertGreaterThan(4, $this->h->maintenance->eraseTenant(new TenantRef('acme')));
        foreach ([$this->tables->connection(), $this->tables->writeLog(), $this->tables->zoneSnapshot(), $this->tables->refreshState()] as $table) {
            self::assertSame(0, TestDatabase::int($this->h->connection->fetchOne('SELECT COUNT(*) FROM ' . $table . ' WHERE tenant_id = ?', ['acme'])), $table);
        }
        self::assertGreaterThan(0, $this->h->reader->zones(Harness::ctx('globex'))->total, 'another tenant keeps its data');
        self::assertSame(0, $this->h->maintenance->eraseTenant(new TenantRef('acme')));

        $off = new DbalDataEraser($this->h->connection, $this->tables, false);
        self::assertSame(0, $off->purgeConnectionChunk(new TenantRef('globex'), $other, 10));
        self::assertGreaterThan(0, $off->eraseTenantChunk(new TenantRef('globex'), 1));
        self::assertSame([], $off->removing($other->value, 10));
        self::assertSame([], $this->h->snapshot->targets(false, 'ffffffff-ffff-7fff-bfff-ffffffffffff', 10));
        self::assertSame(0, $this->h->snapshot->purgeTombstones(new DateTimeImmutable('2000-01-01'), 10));
    }

    #[Test]
    public function theStoreKeepsHeldRowsAndRecordsEnrichmentGaps(): void
    {
        $tenant  = new TenantRef('acme');
        $limited = new ConnectionId($this->h->connect('acme', 'Limited', $this->h->token(null, [Harness::ACC1], ['zone_read', 'dns_read', 'account_read'])));
        $zoneId  = $this->h->api->addZone(Harness::ACC1, 'example.com');
        $record  = $this->h->api->addRecord($zoneId, ['type' => 'A', 'name' => 'example.com', 'content' => '192.0.2.1']);
        $this->h->refresher->refreshNow(Harness::ctx(), $limited);
        $view = $this->h->reader->zones(Harness::ctx(), new ZoneFilter($limited))->items[0];
        self::assertSame(['ssl_mode' => 'scope_missing', 'registrar_expires_on' => 'scope_missing'], array_map(static fn (EnrichmentGap $gap): string => $gap->value, $view->gaps));
        self::assertNull($view->sslMode);

        // A record row written locally after a fetch began is kept by that run; an empty batch changes nothing.
        $started = $this->h->clock->now();
        $this->h->connection->executeStatement('UPDATE ' . $this->tables->recordSnapshot() . ' SET local_written_at = ?', ['2099-01-01 00:00:00']);
        $found = $this->h->provider->findRecord($this->h->token(), new ProviderZoneId($zoneId), new ProviderRecordId($record));
        self::assertNotNull($found);
        $counts = $this->h->runner->write(fn (): array => $this->h->snapshot->applyRecords($tenant, $limited, $view->id, [$found], 99, $started, $started));
        self::assertSame(['added' => 0, 'changed' => 0], $counts);
        self::assertSame(['added' => 0, 'changed' => 0], $this->h->snapshot->applyRecords($tenant, $limited, $view->id, [], 99, $started, $started));

        // A local create of a zone the snapshot already holds writes over it.
        $zone = $this->h->provider->findZone($this->h->token(), new ProviderZoneId($zoneId));
        self::assertNotNull($zone);
        $this->h->runner->write(fn () => $this->h->snapshot->writeZone($tenant, $limited, $zone, $this->h->clock->now()));
        self::assertSame(2, $this->h->snapshot->zoneVersion($tenant, $limited, new ProviderZoneId($zoneId)));

        self::assertSame(0, Harness::fresh()->maintenance->purgeTombstones(), 'no snapshot, nothing to purge');
    }

    #[Test]
    public function aRemovalThatLosesTheVersionRaceIsStale(): void
    {
        $eraser = new class implements DnsDataEraserInterface {
            public function markRemoving(TenantRef $tenant, ConnectionId $connection, int $expectedVersion, DateTimeImmutable $now): bool
            {
                return false;
            }

            public function purgeConnectionChunk(TenantRef $tenant, ConnectionId $connection, int $limit): int
            {
                return 0;
            }

            public function deleteRemoving(TenantRef $tenant, ConnectionId $connection): bool
            {
                return false;
            }

            public function removing(?string $afterId, int $limit): array
            {
                return [];
            }

            public function eraseTenantChunk(TenantRef $tenant, int $limit): int
            {
                return 0;
            }
        };
        $service = new DnsConnectionService(new DnsKitGuard($this->h->checker, $this->h->checker), $this->h->registry, $this->h->store, $this->h->access, $this->h->box, $this->h->runner, $this->h->writes, $this->h->settings, new UuidV7IdGenerator(), $this->h->clock, $eraser, $this->h->purges);
        $this->expectException(StaleDnsRecordException::class);
        $service->remove(Harness::ctx(), $this->conn, 1);
    }

    /**
     * @param list<ZoneSnapshotView> $zones
     *
     * @return list<string>
     */
    private function names(array $zones): array
    {
        return array_map(static fn (ZoneSnapshotView $zone): string => $zone->name->value, $zones);
    }

    private function rows(Harness $h, string $table): int
    {
        return TestDatabase::int($h->connection->fetchOne('SELECT COUNT(*) FROM ' . $table));
    }
}
