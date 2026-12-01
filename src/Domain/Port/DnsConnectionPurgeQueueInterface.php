<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Port;

use Nowo\DnsKitBundle\Domain\Value\ConnectionId;
use Nowo\DnsKitBundle\Domain\Value\TenantRef;

/**
 * Where the chunked purge of a removed connection goes (0.2.0, audit ZFY-F4): the removal only marks the connection
 * `removing` (it is then gone everywhere) and hands the deletion of its snapshot and row to a Messenger message, or,
 * without Messenger, to `nowo:dns-kit:connection:purge` and the Scheduler bridge. A web request never deletes a large
 * snapshot inline.
 */
interface DnsConnectionPurgeQueueInterface
{
    /**
     * Sends one purge request for a connection marked `removing` (ids only).
     */
    public function enqueue(TenantRef $tenant, ConnectionId $connection): void;
}
