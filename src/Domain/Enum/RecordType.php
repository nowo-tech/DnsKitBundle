<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Enum;

use function in_array;

/**
 * The record types the kit manages (contract section 5.3). Other provider types (NS, SOA, PTR, ...) are skipped when
 * listing.
 */
enum RecordType: string
{
    case A     = 'A';
    case AAAA  = 'AAAA';
    case CNAME = 'CNAME';
    case TXT   = 'TXT';
    case MX    = 'MX';
    case CAA   = 'CAA';
    case SRV   = 'SRV';

    /**
     * Whether the type can be proxied (A, AAAA, CNAME).
     */
    public function isProxiable(): bool
    {
        return in_array($this, [self::A, self::AAAA, self::CNAME], true);
    }

    /**
     * Whether the type needs a priority (MX, SRV).
     */
    public function needsPriority(): bool
    {
        return $this === self::MX || $this === self::SRV;
    }

    /**
     * Whether the content is structured data (CAA, SRV).
     */
    public function hasData(): bool
    {
        return $this === self::CAA || $this === self::SRV;
    }
}
