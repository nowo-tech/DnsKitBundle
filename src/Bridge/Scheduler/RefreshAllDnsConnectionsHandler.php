<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Bridge\Scheduler;

use Nowo\DnsKitBundle\Application\DnsSnapshotMaintenance;
use Nowo\DnsKitBundle\Application\DnsSnapshotRefresher;

/**
 * Handles {@see RefreshAllDnsConnections}: finishes the connection removals left pending (no Messenger purge), then
 * one refresh request per active connection (debounced like any other
 * request), so the runs spread over the Messenger workers instead of one long scheduled message.
 */
final readonly class RefreshAllDnsConnectionsHandler
{
    /**
     * Wires the refresher and the maintenance.
     */
    public function __construct(private DnsSnapshotRefresher $refresher, private DnsSnapshotMaintenance $maintenance)
    {
    }

    /**
     * Finishes pending connection removals (ZFY-F4), then sends the requests; returns how many were sent.
     */
    public function __invoke(RefreshAllDnsConnections $message): int
    {
        // The message carries nothing: it only marks the schedule's tick.
        unset($message);
        $this->maintenance->purgeRemovingConnections();

        return $this->refresher->enqueueAll();
    }
}
