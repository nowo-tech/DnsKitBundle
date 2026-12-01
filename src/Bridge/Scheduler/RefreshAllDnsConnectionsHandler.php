<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Bridge\Scheduler;

use Nowo\DnsKitBundle\Application\DnsSnapshotRefresher;

/**
 * Handles {@see RefreshAllDnsConnections}: one refresh request per active connection (debounced like any other
 * request), so the runs spread over the Messenger workers instead of one long scheduled message.
 */
final readonly class RefreshAllDnsConnectionsHandler
{
    /**
     * Wires the refresher.
     */
    public function __construct(private DnsSnapshotRefresher $refresher)
    {
    }

    /**
     * Sends the requests; returns how many were sent.
     */
    public function __invoke(): int
    {
        return $this->refresher->enqueueAll();
    }
}
