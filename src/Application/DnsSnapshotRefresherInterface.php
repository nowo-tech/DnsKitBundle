<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Application;

use Nowo\DnsKitBundle\Domain\Dto\DnsCommandContext;
use Nowo\DnsKitBundle\Domain\Dto\RefreshReport;
use Nowo\DnsKitBundle\Domain\Enum\RefreshReason;
use Nowo\DnsKitBundle\Domain\Exception\DnsAccessDeniedException;
use Nowo\DnsKitBundle\Domain\Exception\DnsKitException;
use Nowo\DnsKitBundle\Domain\Value\ConnectionId;
use Nowo\TransactionContract\ConcurrencyConflict;

/**
 * The snapshot refresh (0.2.0, contract section 9, Q-DNS-9): a web action only **requests** a refresh (recorded and,
 * with Messenger, sent as one debounced message; the action answers 202 at once); the console, the Messenger handler
 * and the Scheduler bridge **run** it: lease, fetch first (no transaction, paced), apply in short chunks, sweep,
 * finish. A failed run keeps the snapshot and records the error code and time.
 */
interface DnsSnapshotRefresherInterface
{
    /**
     * Requests a refresh of the connection (`View`; nothing runs here). Returns true when a new request was queued,
     * false when a pending one already covers it (debounce, `refresh.debounce_seconds`).
     *
     * @throws DnsAccessDeniedException
     * @throws DnsKitException `DNS_002` for a foreign or missing connection
     * @throws ConcurrencyConflict
     */
    public function request(DnsCommandContext $context, ConnectionId $connection): bool;

    /**
     * Runs a refresh of the connection now (console, Messenger handler; never a web request). A person's context
     * needs `View`; a system context skips a gated tenant, a missing or invalid connection and a held lease.
     *
     * @throws DnsAccessDeniedException a person's context only
     * @throws DnsKitException `DNS_002` for a person's missing or foreign connection
     */
    public function refreshNow(DnsCommandContext $context, ConnectionId $connection, RefreshReason $reason = RefreshReason::Manual): RefreshReport;

    /**
     * Runs a refresh of every connection of the context's tenant.
     *
     * @throws DnsAccessDeniedException a person's context only
     *
     * @return list<RefreshReport>
     */
    public function refreshTenant(DnsCommandContext $context): array;
}
