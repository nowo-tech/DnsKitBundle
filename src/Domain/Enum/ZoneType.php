<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Enum;

/**
 * Type of a provider zone (full, partial, secondary); Unknown covers any other value.
 */
enum ZoneType: string
{
    case Full      = 'full';
    case Partial   = 'partial';
    case Secondary = 'secondary';
    case Unknown   = 'unknown';
}
