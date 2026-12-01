<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Infrastructure\Support;

use Nowo\DnsKitBundle\Domain\Port\DnsConnectionPurgeQueueInterface;
use Nowo\DnsKitBundle\Domain\Value\ConnectionId;
use Nowo\DnsKitBundle\Domain\Value\TenantRef;

/**
 * {@see DnsConnectionPurgeQueueInterface} without Messenger: sends nothing. The connection stays `removing` (hidden
 * everywhere) until `nowo:dns-kit:connection:purge` or the Scheduler bridge deletes its snapshot and its row.
 */
final readonly class DeferredDnsConnectionPurgeQueue implements DnsConnectionPurgeQueueInterface
{
    /**
     * {@inheritDoc}
     */
    public function enqueue(TenantRef $tenant, ConnectionId $connection): void
    {
    }
}
