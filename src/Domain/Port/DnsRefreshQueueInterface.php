<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Port;

use Nowo\DnsKitBundle\Domain\Enum\RefreshReason;
use Nowo\DnsKitBundle\Domain\Value\ConnectionId;
use Nowo\DnsKitBundle\Domain\Value\TenantRef;

/**
 * Where a refresh request goes (contract section 9.1, Q-DNS-9): a Messenger message by default when a bus exists;
 * otherwise nowhere, and the request recorded in the refresh state waits for the next console or scheduled run. A
 * web request never runs a refresh inline.
 */
interface DnsRefreshQueueInterface
{
    /**
     * Sends one refresh request for the connection (ids and the reason only; never a token).
     */
    public function enqueue(TenantRef $tenant, ConnectionId $connection, RefreshReason $reason): void;
}
