<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Tests\Integration\Database;

use Nowo\DnsKitBundle\Application\DnsConnectionService;
use Nowo\DnsKitBundle\Application\DnsKitGuard;
use Nowo\DnsKitBundle\Bridge\Scheduler\RefreshAllDnsConnections;
use Nowo\DnsKitBundle\Bridge\Scheduler\RefreshAllDnsConnectionsHandler;
use Nowo\DnsKitBundle\Domain\Dto\DnsRecord;
use Nowo\DnsKitBundle\Domain\Dto\PageRequest;
use Nowo\DnsKitBundle\Domain\Dto\RecordFilter;
use Nowo\DnsKitBundle\Domain\Dto\RefreshReport;
use Nowo\DnsKitBundle\Domain\Dto\SnapshotPage;
use Nowo\DnsKitBundle\Domain\Dto\Zone;
use Nowo\DnsKitBundle\Domain\Dto\ZoneFilter;
use Nowo\DnsKitBundle\Domain\Dto\ZoneSnapshotView;
use Nowo\DnsKitBundle\Domain\Enum\ConnectionStatus;
use Nowo\DnsKitBundle\Domain\Enum\RecordType;
use Nowo\DnsKitBundle\Domain\Enum\RefreshOutcome;
use Nowo\DnsKitBundle\Domain\Enum\ZoneStatus;
use Nowo\DnsKitBundle\Domain\Exception\DnsNotFoundException;
use Nowo\DnsKitBundle\Domain\Port\DnsConnectionPurgeQueueInterface;
use Nowo\DnsKitBundle\Domain\Value\ConnectionId;
use Nowo\DnsKitBundle\Domain\Value\DnsSubjectRef;
use Nowo\DnsKitBundle\Domain\Value\ProviderZoneId;
use Nowo\DnsKitBundle\Domain\Value\SealedSecret;
use Nowo\DnsKitBundle\Domain\Value\TenantRef;
use Nowo\DnsKitBundle\Infrastructure\Dbal\TableNames;
use Nowo\DnsKitBundle\Infrastructure\Support\SingleTenantResolver;
use Nowo\DnsKitBundle\Infrastructure\Support\UuidV7IdGenerator;
use Nowo\DnsKitBundle\Infrastructure\Symfony\Command\CommandSupport;
use Nowo\DnsKitBundle\Infrastructure\Symfony\Command\ConnectionRemoveCommand;
use Nowo\DnsKitBundle\Tests\Support\Harness;
use Nowo\DnsKitBundle\Tests\Support\TestDatabase;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

use function array_key_last;
use function array_map;
use function count;
use function sprintf;

/**
 * The fixes of the 0.2.0 delta audit ZGB (0.2.1): a failed purge hand-off after a committed removal (L1), refresh
 * units that lock the connection row and require it active so a refresh racing a purge leaves no orphan rows (L2), the
 * sealed token blanked at removal (L3), per-row filtering of the live lists (L4), exact totals of narrowed snapshot
 * lists (L5), the scheduled tick that refreshes before it purges (L6), raw keyset paging of removing connections (I1),
 * a hidden zone answered as not found (I2) and the console removal that exits 0 when only its purge conflicts (I3).
 */
final class ZgbFoldInTest extends TestCase
{
    private Harness $h;

    private ConnectionId $conn;

    private TenantRef $tenant;

    private TableNames $tables;

    protected function setUp(): void
    {
        $this->h      = Harness::withSnapshot();
        $this->conn   = new ConnectionId($this->h->connect());
        $this->tenant = new TenantRef('acme');
        $this->tables = new TableNames();
    }

    protected function tearDown(): void
    {
        $this->h->connection->close();
    }

    #[Test]
    public function aPurgeHandOffThatFailsNeverFailsTheCommittedRemoval(): void
    {
        $failing = new class implements DnsConnectionPurgeQueueInterface {
            public function enqueue(TenantRef $tenant, ConnectionId $connection): void
            {
                throw new RuntimeException('transport down');
            }
        };
        $service = new DnsConnectionService(new DnsKitGuard($this->h->checker, $this->h->checker), $this->h->registry, $this->h->store, $this->h->access, $this->h->box, $this->h->runner, $this->h->writes, $this->h->settings, new UuidV7IdGenerator(), $this->h->clock, $this->h->eraser, $failing, $this->h->logger);
        $service->remove(Harness::ctx(), $this->conn, 1);

        self::assertSame(ConnectionStatus::Removing, $this->h->store->find($this->tenant, $this->conn)?->status, 'the removal is committed');
        self::assertTrue($this->h->logger->has('DNS kit could not hand off the purge of a removed connection; connection:purge finishes it.'));
        self::assertSame(1, $this->h->maintenance->purgeRemovingConnections(), 'connection:purge finishes it');
        self::assertNull($this->h->store->find($this->tenant, $this->conn));
    }

    #[Test]
    public function theSealedTokenIsBlankedWhenTheConnectionIsMarkedRemoving(): void
    {
        $kept = new ConnectionId($this->h->connect('acme', 'Kept'));
        $this->h->connections->remove(Harness::ctx(), $this->conn, 1);

        $row = $this->h->connection->fetchAssociative('SELECT token_sealed, token_key_id FROM ' . $this->tables->connection() . ' WHERE id = ?', [$this->conn->value]);
        self::assertSame(['token_sealed' => SealedSecret::removed()->envelope(), 'token_key_id' => SealedSecret::REMOVED], $row, 'no secret left while the purge waits');
        self::assertSame('k1', $this->h->store->find($this->tenant, $kept)?->sealedToken->keyId, 'other connections keep theirs');
        self::assertSame(['resealed' => 0, 'skipped' => 1, 'invalid' => 0, 'unavailable' => 0], $this->h->rotation->rotate(), 'the rotation leaves a removing connection alone');
        self::assertSame(ConnectionStatus::Removing, $this->h->store->find($this->tenant, $this->conn)?->status);
    }

    #[Test]
    public function aRequestRacingAPurgeCreatesNoStateRow(): void
    {
        // The follow-up read the connection active; the removal and the purge commit before its request unit.
        $this->h->runner->beforeNextWrite = function (): void {
            $this->h->runner->write(fn (): bool => $this->h->eraser->markRemoving($this->tenant, $this->conn, 1, $this->h->clock->now()));
            $this->h->maintenance->purgeConnection($this->tenant, $this->conn);
        };
        $this->h->refresher->followUp($this->tenant, $this->conn);

        self::assertNull($this->h->store->find($this->tenant, $this->conn));
        self::assertSame(0, $this->rows($this->tables->refreshState()), 'no orphan state row');
        self::assertSame([], $this->h->queue->sent);
    }

    #[Test]
    public function aRunRacingAPurgeTakesNoLeaseAndWritesNothing(): void
    {
        $this->h->api->addZone(Harness::ACC1, 'example.com');
        // The run loaded the connection active; the removal and the purge commit before its lease unit.
        $this->h->runner->beforeNextWrite = function (): void {
            $this->h->runner->write(fn (): bool => $this->h->eraser->markRemoving($this->tenant, $this->conn, 1, $this->h->clock->now()));
            $this->h->maintenance->purgeConnection($this->tenant, $this->conn);
        };
        $report = $this->h->refresher->refreshNow(Harness::system(), $this->conn);

        self::assertSame([RefreshOutcome::Skipped, RefreshReport::SKIP_CONNECTION], [$report->outcome, $report->skipReason]);
        self::assertSame(0, $this->snapshotRows(), 'no orphan state, zone or record row');
    }

    #[Test]
    public function aConnectionRemovedDuringARunStopsItsNextUnit(): void
    {
        $zone = $this->h->api->addZone(Harness::ACC1, 'example.com');
        $this->h->api->addRecord($zone, ['type' => 'A', 'name' => 'www.example.com', 'content' => '192.0.2.10']);
        $this->h->sleeper->onSleep = function (int $wait): void {
            if ($wait === 1) {
                // Marked removing (not purged yet) while the run fetches: the state row and the lease are still there.
                $this->h->runner->write(fn (): bool => $this->h->eraser->markRemoving($this->tenant, $this->conn, 1, $this->h->clock->now()));
            }
        };
        $report                    = $this->h->refresher->refreshNow(Harness::system(), $this->conn);
        $this->h->sleeper->onSleep = null;

        self::assertSame([RefreshOutcome::Skipped, RefreshReport::SKIP_CONNECTION], [$report->outcome, $report->skipReason]);
        self::assertTrue($this->h->logger->has('DNS kit refresh stopped: the connection is no longer active.'));
        self::assertSame(0, $this->rows($this->tables->zoneSnapshot()) + $this->rows($this->tables->recordSnapshot()), 'nothing applied after the mark');
        self::assertSame(1, $this->h->maintenance->purgeRemovingConnections());
        self::assertSame(0, $this->snapshotRows(), 'the purge leaves nothing behind');
    }

    #[Test]
    public function theLiveListsLeaveOutDeniedZonesAndRecords(): void
    {
        $shop = $this->h->api->addZone(Harness::ACC1, 'shop.example');
        $this->h->api->addZone(Harness::ACC1, 'blog.example');
        $this->h->api->addRecord($shop, ['type' => 'A', 'name' => 'www.shop.example', 'content' => '192.0.2.1']);
        $secret                   = $this->h->api->addRecord($shop, ['type' => 'TXT', 'name' => 'secret.shop.example', 'content' => 'hidden-value']);
        $blog                     = array_key_last($this->h->api->zones());
        $this->h->checker->denies = static fn (DnsSubjectRef $s): bool => $s->zone?->value === $blog || $s->record?->value === $secret;

        $zones = $this->h->zones->listLive(Harness::ctx(), $this->conn);
        self::assertSame(['shop.example'], array_map(static fn (Zone $zone): string => $zone->name->value, $zones->items));
        $records = $this->h->records->listLive(Harness::ctx(), $this->conn, new ProviderZoneId($shop));
        self::assertSame(['www.shop.example'], array_map(static fn (DnsRecord $record): string => $record->name->value, $records->items));
        self::assertCount(2, $this->h->records->listLive(Harness::system(), $this->conn, new ProviderZoneId($shop))->items, 'a system run sees every row');
    }

    #[Test]
    public function narrowedSnapshotListsCountOnlyPermittedRowsAndAHiddenZoneIsNotFound(): void
    {
        $shop = $this->h->api->addZone(Harness::ACC1, 'shop.example');
        $blog = $this->h->api->addZone(Harness::ACC1, 'blog.example');
        $this->h->api->addRecord($shop, ['type' => 'A', 'name' => 'www.shop.example', 'content' => '192.0.2.1']);
        $secret = $this->h->api->addRecord($shop, ['type' => 'TXT', 'name' => 'secret.shop.example', 'content' => 'hidden-value']);
        for ($i = 0; $i < 250; ++$i) {
            $this->h->api->addRecord($shop, ['type' => 'A', 'name' => sprintf('h%03d.shop.example', $i), 'content' => '192.0.2.2']);
        }
        $this->h->refresher->refreshNow(Harness::system(), $this->conn);
        $zone                     = $this->h->reader->zones(Harness::ctx(), new ZoneFilter(search: 'shop'))->items[0];
        $blogView                 = $this->h->reader->zones(Harness::ctx(), new ZoneFilter(search: 'blog'))->items[0];
        $this->h->checker->denies = static fn (DnsSubjectRef $s): bool => $s->zone?->value === $blog || $s->record?->value === $secret;

        // A search on the text of a hidden record answers 0, not 1 (no oracle on its content).
        self::assertSame(0, $this->h->reader->records(Harness::ctx(), $zone->id, new RecordFilter(search: 'hidden-val'))->total);
        self::assertSame(1, $this->h->reader->records(Harness::system(), $zone->id, new RecordFilter(search: 'hidden-val'))->total);
        self::assertSame(0, $this->h->reader->records(Harness::ctx(), $zone->id, new RecordFilter(RecordType::TXT))->total);
        // Matches beyond one store page are checked and paged over the permitted rows.
        $page2 = $this->h->reader->records(Harness::ctx(), $zone->id, new RecordFilter(search: 'shop.example'), new PageRequest(2, 200));
        self::assertSame([251, 51], [$page2->total, count($page2->items)]);
        // Unfiltered, a hidden row still counts (E15) but is never shown.
        $all = $this->h->reader->records(Harness::ctx(), $zone->id);
        self::assertSame(252, $all->total);
        self::assertSame(0, $this->h->reader->zones(Harness::ctx(), new ZoneFilter(search: 'blog'))->total);
        self::assertSame(0, $this->h->reader->zones(Harness::ctx(), new ZoneFilter(status: ZoneStatus::Active, search: 'blog'))->total);
        self::assertSame(2, $this->h->reader->zones(Harness::ctx())->total);

        foreach ([fn (): ZoneSnapshotView => $this->h->reader->zone(Harness::ctx(), $blogView->id), fn (): SnapshotPage => $this->h->reader->records(Harness::ctx(), $blogView->id)] as $call) {
            try {
                $call();
                self::fail('a hidden zone is not found');
            } catch (DnsNotFoundException) {
            }
        }
    }

    #[Test]
    public function theScheduledTickSendsItsRequestsEvenWhenThePurgeConflicts(): void
    {
        $removing = new ConnectionId($this->h->connect('acme', 'Old'));
        $this->h->runner->write(fn (): bool => $this->h->eraser->markRemoving($this->tenant, $removing, 1, $this->h->clock->now()));
        $handler = new RefreshAllDnsConnectionsHandler($this->h->refresher, $this->h->maintenance, $this->h->logger);

        // Write 1 is the active connection's request, write 2 the purge's first chunk.
        $this->h->runner->failNext(2);
        self::assertSame(1, $handler(new RefreshAllDnsConnections()));
        self::assertSame([['acme', $this->conn->value, 'schedule']], $this->h->queue->sent);
        self::assertTrue($this->h->logger->has('DNS kit could not finish the pending connection removals; the next tick resumes them.'));
        self::assertNotNull($this->h->store->find($this->tenant, $removing));

        $this->h->clock->sleep(5);
        self::assertSame(0, $handler(new RefreshAllDnsConnections()), 'debounced: the request is still pending');
        self::assertNull($this->h->store->find($this->tenant, $removing), 'the next tick resumes the purge');
    }

    #[Test]
    public function aMalformedRemovingRowNeverEndsThePagingEarly(): void
    {
        $second = new ConnectionId($this->h->connect('acme', 'Second'));
        $third  = new ConnectionId($this->h->connect('acme', 'Third'));
        $this->h->connection->executeStatement('UPDATE ' . $this->tables->connection() . ' SET status = ?', [ConnectionStatus::Removing->value]);
        // Sorts before every UUID and is skipped as malformed.
        $this->h->connection->executeStatement('UPDATE ' . $this->tables->connection() . ' SET id = ? WHERE id = ?', ['00000000-not-an-id', $third->value]);

        $page = $this->h->eraser->removing(null, 2);
        self::assertSame([$this->conn->value, $second->value], array_map(static fn (array $pair): string => $pair[1]->value, $page), 'two valid rows, the malformed one skipped');
        self::assertSame([], $this->h->eraser->removing($second->value, 2));
    }

    #[Test]
    public function theConsoleRemovalExitsZeroWhenOnlyItsPurgeConflicts(): void
    {
        $command = new CommandTester(new ConnectionRemoveCommand($this->h->connections, new CommandSupport(new SingleTenantResolver()), $this->h->maintenance));
        // Write 1 marks the connection removing, write 2 is the purge's first chunk.
        $this->h->runner->failNext(2);
        self::assertSame(Command::SUCCESS, $command->execute(['id' => $this->conn->value, '--tenant' => 'acme', '--expected-version' => '1']), $command->getDisplay());
        self::assertStringContainsString('removed; purge', $command->getDisplay());
        self::assertSame(ConnectionStatus::Removing, $this->h->store->find($this->tenant, $this->conn)?->status);
    }

    /**
     * Rows of a table.
     */
    private function rows(string $table): int
    {
        return TestDatabase::int($this->h->connection->fetchOne('SELECT COUNT(*) FROM ' . $table));
    }

    /**
     * Rows of the three snapshot tables.
     */
    private function snapshotRows(): int
    {
        return $this->rows($this->tables->refreshState()) + $this->rows($this->tables->zoneSnapshot()) + $this->rows($this->tables->recordSnapshot());
    }
}
