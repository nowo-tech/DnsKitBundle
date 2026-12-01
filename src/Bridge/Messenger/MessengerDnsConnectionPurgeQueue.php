<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Bridge\Messenger;

use Nowo\DnsKitBundle\Domain\Port\DnsConnectionPurgeQueueInterface;
use Nowo\DnsKitBundle\Domain\Value\ConnectionId;
use Nowo\DnsKitBundle\Domain\Value\TenantRef;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * {@see DnsConnectionPurgeQueueInterface} on Symfony Messenger: dispatches one {@see PurgeDnsConnection}.
 */
final readonly class MessengerDnsConnectionPurgeQueue implements DnsConnectionPurgeQueueInterface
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
    public function enqueue(TenantRef $tenant, ConnectionId $connection): void
    {
        $this->bus->dispatch(new PurgeDnsConnection($tenant->value, $connection->value));
    }
}
