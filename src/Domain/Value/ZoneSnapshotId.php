<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Value;

use Nowo\DnsKitBundle\Domain\Exception\DnsNotFoundException;

use function preg_match;

/**
 * The bundle id of a zone snapshot row (0.2.0): a lower-case UUIDv7. A malformed id cannot exist, so it answers "not
 * found" (`DNS_002`), like a foreign one.
 */
final readonly class ZoneSnapshotId
{
    /**
     * @throws DnsNotFoundException
     */
    public function __construct(public string $value)
    {
        if (preg_match(ConnectionId::PATTERN, $value) !== 1) {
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
