<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Enum;

/**
 * Status of a provider zone (Cloudflare values; to verify the list against the Cloudflare docs). Unknown covers any value the provider adds.
 */
enum ZoneStatus: string
{
    case Active       = 'active';
    case Pending      = 'pending';
    case Initializing = 'initializing';
    case Moved        = 'moved';
    case Deleted      = 'deleted';
    case Deactivated  = 'deactivated';
    case ReadOnly     = 'read_only';
    case Unknown      = 'unknown';
}
