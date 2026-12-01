<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Infrastructure\Symfony\Event;

/**
 * {@see DnsKitEvents::CONNECTION_ACCESS_CHECK}: a person check about a connection (or the tenant's DNS area, with no subject): view, manage connections, create a zone.
 */
final class ConnectionAccessCheckEvent extends DnsAccessCheckEvent
{
    /**
     * {@inheritDoc}
     */
    public function name(): string
    {
        return DnsKitEvents::CONNECTION_ACCESS_CHECK;
    }
}
