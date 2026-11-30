<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Enum;

/**
 * Status of a provider token after a check: Invalid when the provider does not accept it at all.
 */
enum TokenStatus: string
{
    case Active   = 'active';
    case Disabled = 'disabled';
    case Expired  = 'expired';
    case Invalid  = 'invalid';
}
