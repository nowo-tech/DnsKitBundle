<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Infrastructure\Symfony\Event;

/**
 * {@see DnsKitEvents::ZONE_ACCESS_CHECK}: a person check about a zone of a connection (view, create a record, delete the zone).
 */
final class ZoneAccessCheckEvent extends DnsAccessCheckEvent
{
    /**
     * {@inheritDoc}
     */
    public function name(): string
    {
        return DnsKitEvents::ZONE_ACCESS_CHECK;
    }
}
