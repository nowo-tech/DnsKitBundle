<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Value;

use Nowo\DnsKitBundle\Domain\Exception\DnsValidationException;

/**
 * The host tenant (Beacon: its billing account id) that owns every row: opaque, exact (REQ-SEC-006). Every lookup is `(tenant_id, id)`.
 */
final readonly class TenantRef
{
    /**
     * @param string $value {@see ExactId::PATTERN}
     *
     * @throws DnsValidationException
     */
    public function __construct(public string $value)
    {
        if (!ExactId::isValid($value)) {
            throw new DnsValidationException('tenant_invalid');
        }
    }

    /**
     * Byte-exact equality.
     */
    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }
}
