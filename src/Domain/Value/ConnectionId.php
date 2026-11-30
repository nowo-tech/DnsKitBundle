<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Value;

use Nowo\DnsKitBundle\Domain\Exception\DnsNotFoundException;

use function preg_match;

/**
 * The bundle id of a connection: a lower-case UUIDv7. A malformed id cannot exist, so it answers "not found"
 * (`DNS_002`), like a foreign one.
 */
final readonly class ConnectionId
{
    /** The pattern (anchored, `/D`). */
    public const PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/D';

    /**
     * @throws DnsNotFoundException
     */
    public function __construct(public string $value)
    {
        if (!self::isValid($value)) {
            throw new DnsNotFoundException();
        }
    }

    /**
     * Whether the value is a lower-case UUIDv7.
     */
    public static function isValid(string $value): bool
    {
        return preg_match(self::PATTERN, $value) === 1;
    }

    /**
     * Byte-exact equality.
     */
    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }
}
