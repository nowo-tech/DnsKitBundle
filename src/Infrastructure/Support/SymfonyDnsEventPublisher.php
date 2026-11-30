<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Infrastructure\Support;

use Nowo\DnsKitBundle\Domain\Event\DnsEvent;
use Nowo\DnsKitBundle\Domain\Port\DnsEventPublisherInterface;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * {@see DnsEventPublisherInterface} on a PSR-14 dispatcher (the event's class name is its name; see
 * `Infrastructure\Symfony\Event\DnsKitEvents`). Without a dispatcher nothing is published.
 */
final readonly class SymfonyDnsEventPublisher implements DnsEventPublisherInterface
{
    /**
     * Wires the dispatcher.
     */
    public function __construct(private ?EventDispatcherInterface $dispatcher = null)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function publish(DnsEvent $event): void
    {
        $this->dispatcher?->dispatch($event);
    }
}
