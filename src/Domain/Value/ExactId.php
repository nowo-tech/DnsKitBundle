<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Value;

use function preg_match;

/**
 * The exact-identifier rule shared by tenant and actor refs (REQ-SEC-006): 1-128 visible ASCII characters, no space,
 * no control character, compared byte for byte (no trim, no case folding), so `ORG-1` never matches `org-1` or
 * `ORG-1 `.
 */
final class ExactId
{
    /** The pattern (anchored, `/D`). */
    public const PATTERN = '/\A[\x21-\x7E]{1,128}\z/D';

    /**
     * Whether the value is an exact identifier.
     */
    public static function isValid(string $value): bool
    {
        return preg_match(self::PATTERN, $value) === 1;
    }
}
