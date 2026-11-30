<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Infrastructure\Secret;

use SensitiveParameter;

use function base64_decode;
use function base64_encode;
use function is_string;
use function rtrim;
use function strtr;

/**
 * base64url without padding (the payload of a sealed envelope).
 *
 * @internal
 */
final class Base64Url
{
    /**
     * Encodes bytes.
     */
    public static function encode(#[SensitiveParameter] string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /**
     * Decodes text, or null when it is not base64url.
     */
    public static function decode(string $text): ?string
    {
        $decoded = base64_decode(strtr($text, '-_', '+/'), true);

        return is_string($decoded) ? $decoded : null;
    }
}
