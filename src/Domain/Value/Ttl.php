<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Value;

use Nowo\DnsKitBundle\Domain\Exception\DnsValidationException;

/**
 * A record TTL in seconds: `1` (automatic) or 30-86400. The provider's minimum ({@see
 * \Nowo\DnsKitBundle\Domain\Dto\ProviderCapabilities::$minTtl}) is checked by the services.
 */
final readonly class Ttl
{
    /** Automatic TTL. */
    public const AUTOMATIC = 1;

    /** Lowest explicit TTL any provider may accept. */
    public const MIN = 30;

    /** Highest TTL. */
    public const MAX = 86400;

    /**
     * @throws DnsValidationException `ttl_out_of_range`
     */
    public function __construct(public int $seconds)
    {
        if ($seconds !== self::AUTOMATIC && ($seconds < self::MIN || $seconds > self::MAX)) {
            throw new DnsValidationException('ttl_out_of_range');
        }
    }

    /**
     * Whether the TTL is automatic.
     */
    public function isAutomatic(): bool
    {
        return $this->seconds === self::AUTOMATIC;
    }
}
