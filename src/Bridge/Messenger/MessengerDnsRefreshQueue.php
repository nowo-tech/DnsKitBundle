<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Bridge\Messenger;

use Nowo\DnsKitBundle\Domain\Enum\RefreshReason;
use Nowo\DnsKitBundle\Domain\Port\DnsRefreshQueueInterface;
use Nowo\DnsKitBundle\Domain\Value\ConnectionId;
use Nowo\DnsKitBundle\Domain\Value\TenantRef;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * {@see DnsRefreshQueueInterface} on Symfony Messenger (`refresh.queue: messenger`, or `auto` with a message bus):
 * dispatches one {@see RefreshDnsConnection}. The host routes it to an asynchronous transport; on a synchronous one
 * the handler would run the refresh in the request, which the kit's docs advise against (Q-DNS-9).
 */
final readonly class MessengerDnsRefreshQueue implements DnsRefreshQueueInterface
{
    /**
     * Wires the bus.
     */
    public function __construct(private MessageBusInterface $bus)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function enqueue(TenantRef $tenant, ConnectionId $connection, RefreshReason $reason): void
    {
        $this->bus->dispatch(new RefreshDnsConnection($tenant->value, $connection->value, $reason->value));
    }
}
