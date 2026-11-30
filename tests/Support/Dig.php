<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Tests\Support;

use function array_key_exists;
use function is_array;

/**
 * Reads a nested value of a decoded structure (null when a level is missing).
 */
final class Dig
{
    public static function in(mixed $value, string|int ...$path): mixed
    {
        foreach ($path as $key) {
            if (!is_array($value) || !array_key_exists($key, $value)) {
                return null;
            }
            $value = $value[$key];
        }

        return $value;
    }
}
