<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Infrastructure\Support;

use Nowo\DnsKitBundle\Domain\Enum\RefreshReason;
use Nowo\DnsKitBundle\Domain\Port\DnsRefreshQueueInterface;
use Nowo\DnsKitBundle\Domain\Value\ConnectionId;
use Nowo\DnsKitBundle\Domain\Value\TenantRef;

/**
 * {@see DnsRefreshQueueInterface} without Messenger (`refresh.queue: none`, or `auto` without a message bus): sends
 * nothing. The request stays recorded in the refresh state (`requested_at`) and the next
 * `nowo:dns-kit:refresh --requested` or scheduled run picks it up; the web request never refreshes inline.
 */
final readonly class DeferredDnsRefreshQueue implements DnsRefreshQueueInterface
{
    /**
     * {@inheritDoc}
     */
    public function enqueue(TenantRef $tenant, ConnectionId $connection, RefreshReason $reason): void
    {
    }
}
