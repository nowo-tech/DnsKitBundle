<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Enum;

/**
 * The zone SSL mode (read-only enrichment, contract F3); Unknown covers any other value.
 */
enum SslMode: string
{
    case Off      = 'off';
    case Flexible = 'flexible';
    case Full     = 'full';
    case Strict   = 'strict';
    case Unknown  = 'unknown';
}
