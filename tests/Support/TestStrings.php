<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Tests\Support;

use function is_scalar;

/**
 * A database value as text (null and non-scalars as '').
 */
final class TestStrings
{
    public static function of(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
