<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Tests\Integration\Database;

use Doctrine\DBAL\Connection;
use Nowo\DnsKitBundle\Domain\Dto\RefreshReport;
use Nowo\DnsKitBundle\Domain\Enum\RefreshOutcome;
use Nowo\DnsKitBundle\Domain\Value\ConnectionId;
use Nowo\DnsKitBundle\Domain\Value\TenantRef;
use Nowo\DnsKitBundle\Tests\Support\Harness;
use Nowo\DnsKitBundle\Tests\Support\TestDatabase;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Two-connection races of the snapshot on a real database (REQ-RUNTIME-003, contract section 10; skipped on SQLite,
 * run by the CI "Databases" job): a lease held by an uncommitted run makes another run skip (never two runs of one
 * connection), and a removal in progress hides the connection's zones from the reader of another worker.
 */
final class SnapshotRacesTest extends TestCase
{
    private Harness $a;

    private Harness $b;

    private Connection $other;

    protected function setUp(): void
    {
        if (!TestDatabase::isServer()) {
            self::markTestSkipped('Two-connection races need a database server (NOWO_TEST_DATABASE_URL).');
        }
        $this->a     = Harness::withSnapshot();
        $this->other = TestDatabase::connection();
        TestDatabase::shortLockWait($this->other);
        $this->b = $this->a->twin($this->other);
    }

    protected function tearDown(): void
    {
        if (!TestDatabase::isServer()) {
            return;
        }
        if ($this->a->connection->isTransactionActive()) {
            $this->a->connection->rollBack();
        }
        $this->other->close();
        $this->a->connection->close();
    }

    #[Test]
    public function aLeaseBeingTakenMakesTheOtherRunSkip(): void
    {
        $id     = new ConnectionId($this->a->connect());
        $tenant = new TenantRef('acme');
        $this->a->api->addZone(Harness::ACC1, 'example.com');
        $this->a->runner->write(fn () => $this->a->snapshot->ensureState($tenant, $id));

        $this->a->connection->beginTransaction();
        $now = $this->a->clock->now();
        self::assertSame(1, $this->a->snapshot->lease($tenant, $id, 'run-a', $now, $now->modify('+300 seconds')));
        $report = $this->b->refresher->refreshNow(Harness::ctx(), $id);
        self::assertSame([RefreshOutcome::Skipped, RefreshReport::SKIP_RUNNING], [$report->outcome, $report->skipReason]);
        $this->a->connection->rollBack();

        self::assertSame(RefreshOutcome::Refreshed, $this->b->refresher->refreshNow(Harness::ctx(), $id)->outcome);
        self::assertSame(1, $this->a->reader->zones(Harness::ctx())->total);
    }

    #[Test]
    public function aCommittedRemovalHidesTheZonesFromOtherWorkers(): void
    {
        $id = new ConnectionId($this->a->connect());
        $this->a->api->addZone(Harness::ACC1, 'example.com');
        $this->a->refresher->refreshNow(Harness::ctx(), $id);
        self::assertSame(1, $this->b->reader->zones(Harness::ctx())->total);
        $this->a->runner->write(fn (): bool => $this->a->eraser->markRemoving(new TenantRef('acme'), $id, 1, $this->a->clock->now()));
        self::assertSame(0, $this->b->reader->zones(Harness::ctx())->total);
        self::assertSame(RefreshReport::SKIP_CONNECTION, $this->b->refresher->refreshNow(Harness::system(), $id)->skipReason);
        self::assertSame(1, $this->b->maintenance->purgeRemovingConnections());
    }
}
