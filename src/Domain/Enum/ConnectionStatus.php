<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Enum;

/**
 * Status of a stored connection: invalid needs a new token; removing is reserved for the chunked removal of 0.2.0.
 */
enum ConnectionStatus: string
{
    case Active   = 'active';
    case Invalid  = 'invalid';
    case Removing = 'removing';
}
