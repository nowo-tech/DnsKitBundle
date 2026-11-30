<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Tests\Support;

use function base64_encode;
use function bin2hex;
use function random_bytes;

/**
 * Fake tokens for tests: never real credentials. The canary is the fixed fake token of contract section 12.3; the
 * others are random per run.
 */
final class Tokens
{
    /** The canary: a fixed fake token whose every form must stay out of every output. */
    public const CANARY = 'dnskitcanary_Q7xLm2Rv9TzK4pWn8YcB3hJd6FsA1gEu5NoXqZiV';

    /**
     * A random fake token.
     */
    public static function random(string $prefix = 'test_'): string
    {
        return $prefix . bin2hex(random_bytes(20));
    }

    /**
     * A random sodium key, base64.
     */
    public static function key(): string
    {
        return base64_encode(random_bytes(32));
    }
}
