<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Value;

use Nowo\DnsKitBundle\Domain\Exception\DnsNotFoundException;

use function preg_match;

/**
 * A provider account id: 1-64 characters of A-Z, a-z, 0-9, "_" or "-" (no "/", ".", "%", "?" or "#", so it can never
 * change a request path). The adapter narrows it further (Cloudflare: 32 lower-case hex). A malformed id cannot exist,
 * so it answers "not found" (`DNS_002`).
 */
final readonly class ProviderAccountId
{
    /** The pattern (anchored, `/D`). */
    public const PATTERN = '/\A[A-Za-z0-9_-]{1,64}\z/D';

    /**
     * @throws DnsNotFoundException
     */
    public function __construct(public string $value)
    {
        if (preg_match(self::PATTERN, $value) !== 1) {
            throw new DnsNotFoundException();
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
