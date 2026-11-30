<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Value;

use Nowo\DnsKitBundle\Domain\Exception\DnsValidationException;

/**
 * An MX or SRV priority: 0-65535.
 */
final readonly class Priority
{
    /**
     * @throws DnsValidationException `priority_out_of_range`
     */
    public function __construct(public int $value)
    {
        if ($value < 0 || $value > 65535) {
            throw new DnsValidationException('priority_out_of_range');
        }
    }
}
