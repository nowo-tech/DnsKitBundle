<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Value;

use Nowo\DnsKitBundle\Domain\Exception\DnsValidationException;

use function preg_match;

/**
 * A caller's idempotency key (Beacon: one per dialog submit; Q-DNS-11): 8-64 characters of A-Z, a-z, 0-9, ".", "_",
 * ":" and "-", unique per tenant in the write log.
 */
final readonly class IdempotencyKey
{
    /** The pattern (anchored, `/D`). */
    public const PATTERN = '/\A[A-Za-z0-9._:-]{8,64}\z/D';

    /**
     * @throws DnsValidationException `idempotency_key_invalid`
     */
    public function __construct(public string $value)
    {
        if (preg_match(self::PATTERN, $value) !== 1) {
            throw new DnsValidationException('idempotency_key_invalid');
        }
    }
}
