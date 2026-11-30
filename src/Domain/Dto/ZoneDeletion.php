<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Dto;

use Nowo\DnsKitBundle\Domain\Value\ZoneName;

/**
 * The confirmation of a zone delete (Q-DNS-3): the zone name as the person typed it. The service compares it with the
 * provider's current zone name before any delete call.
 */
final readonly class ZoneDeletion
{
    /**
     * Holds the typed name.
     */
    public function __construct(public ZoneName $typedName)
    {
    }
}
