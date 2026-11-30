<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Port;

use Nowo\DnsKitBundle\Domain\Event\DnsEvent;

/**
 * Publishes domain events after the bundle's unit ended (default: the Symfony event dispatcher).
 */
interface DnsEventPublisherInterface
{
    /**
     * Publishes one event.
     */
    public function publish(DnsEvent $event): void;
}
