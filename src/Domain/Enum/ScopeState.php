<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Enum;

/**
 * Whether a token holds a scope: Present and Missing are proven by a probe or the zone permissions; anything else is Unknown, never Present (Q-DNS-7).
 */
enum ScopeState: string
{
    case Present = 'present';
    case Missing = 'missing';
    case Unknown = 'unknown';
}
