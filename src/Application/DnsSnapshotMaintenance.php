<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Application;

use Nowo\DnsKitBundle\Domain\Port\DnsDataEraserInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsKitSettingsProviderInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsSnapshotStoreInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsWriteRunnerInterface;
use Nowo\DnsKitBundle\Domain\Value\ConnectionId;
use Nowo\DnsKitBundle\Domain\Value\TenantRef;
use Nowo\TransactionContract\ConcurrencyConflict;
use Psr\Clock\ClockInterface;

use function count;

/**
 * The chunked deletes behind the operator commands (contract sections 9.3 and 10; console only, no person check: the
 * commands are operator tools): tombstone purge (`snapshot:purge`), the end of interrupted connection removals
 * (`connection:purge`) and tenant erasure (`tenant:erase`). Each chunk is one short unit of at most
 * {@see self::CHUNK} rows, replayed after a lock conflict; a final conflict stops the command (exit 1) and a later
 * run resumes. Stateless.
 */
final readonly class DnsSnapshotMaintenance
{
    /** Rows per unit. */
    public const CHUNK = 500;

    /** Connections read per page. */
    private const PAGE = 100;

    /**
     * Wires the collaborators (`$snapshot` is null when `snapshot.enabled` is off).
     */
    public function __construct(
        private DnsDataEraserInterface $eraser,
        private DnsWriteRunnerInterface $runner,
        private DnsKitSettingsProviderInterface $settings,
        private ClockInterface $clock,
        private ?DnsSnapshotStoreInterface $snapshot = null,
    ) {
    }

    /**
     * Deletes the tombstones older than `snapshot.tombstone_days` with their records. Returns the rows deleted.
     *
     * @throws ConcurrencyConflict
     */
    public function purgeTombstones(): int
    {
        $snapshot = $this->snapshot;
        if (!$snapshot instanceof DnsSnapshotStoreInterface) {
            return 0;
        }
        $before = $this->clock->now()->modify('-' . $this->settings->settings()->tombstoneDays . ' days');
        $total  = 0;
        do {
            $deleted = $this->runner->write(static fn (): int => $snapshot->purgeTombstones($before, self::CHUNK));
            $total += $deleted;
        } while ($deleted > 0);

        return $total;
    }

    /**
     * Deletes a removing connection's snapshot in chunks, then the connection row. Returns the rows deleted.
     *
     * @throws ConcurrencyConflict
     */
    public function purgeConnection(TenantRef $tenant, ConnectionId $connection): int
    {
        $total = 0;
        do {
            $deleted = $this->runner->write(fn (): int => $this->eraser->purgeConnectionChunk($tenant, $connection, self::CHUNK));
            $total += $deleted;
        } while ($deleted > 0);

        return $total + ($this->runner->write(fn (): bool => $this->eraser->deleteRemoving($tenant, $connection)) ? 1 : 0);
    }

    /**
     * Finishes every connection left in `removing` (an interrupted removal). Returns how many connections.
     *
     * @throws ConcurrencyConflict
     */
    public function purgeRemovingConnections(): int
    {
        $count = 0;
        $after = null;
        do {
            // Keyset by id: a connection that cannot be deleted (it changed meanwhile) never stalls the loop (ZFY-F9).
            $page = $this->eraser->removing($after, self::PAGE);
            foreach ($page as [$tenant, $connection]) {
                $this->purgeConnection($tenant, $connection);
                $after = $connection->value;
                ++$count;
            }
        } while (count($page) === self::PAGE);

        return $count;
    }

    /**
     * Deletes everything of a tenant (connections, snapshot, refresh states, write log) in chunks, for account
     * deletion. Returns the rows deleted.
     *
     * @throws ConcurrencyConflict
     */
    public function eraseTenant(TenantRef $tenant): int
    {
        $total = 0;
        do {
            $deleted = $this->runner->write(fn (): int => $this->eraser->eraseTenantChunk($tenant, self::CHUNK));
            $total += $deleted;
        } while ($deleted > 0);

        return $total;
    }
}
