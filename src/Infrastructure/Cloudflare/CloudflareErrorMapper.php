<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Infrastructure\Cloudflare;

use Nowo\DnsKitBundle\Domain\Exception\DnsAlreadyExistsException;
use Nowo\DnsKitBundle\Domain\Exception\DnsAuthenticationException;
use Nowo\DnsKitBundle\Domain\Exception\DnsKitException;
use Nowo\DnsKitBundle\Domain\Exception\DnsNotFoundException;
use Nowo\DnsKitBundle\Domain\Exception\DnsProviderResponseException;
use Nowo\DnsKitBundle\Domain\Exception\DnsProviderUnavailableException;
use Nowo\DnsKitBundle\Domain\Exception\DnsRateLimitedException;
use Nowo\DnsKitBundle\Domain\Exception\DnsScopeMissingException;
use Nowo\DnsKitBundle\Domain\Exception\DnsValidationException;

use function array_intersect;
use function in_array;

/**
 * Maps a Cloudflare refusal to a kit failure by HTTP status and numeric error codes (contract section 7.2). The
 * Cloudflare API v4 schema (https://github.com/cloudflare/api-schemas) shows 7003 ("No route for the URI") and 10000
 * (a registrar domain not found, and the usual "Authentication error"); the other codes stay **to verify**. The
 * status wins over the codes (a 403 is a missing scope whatever its code), and callers of optional calls treat an
 * authentication code as a missing permission. Anything unmapped is a permanent "unexpected answer" (reason
 * `provider_refused`) that keeps the codes only. Cloudflare's `message` strings are never read (they can echo input).
 *
 * @internal
 */
final class CloudflareErrorMapper
{
    /** "Invalid API token" / "Authentication error" style codes (to verify). */
    public const AUTHENTICATION = [1000, 6003, 6111, 9106, 9109, 10000];

    /** "Zone already exists" (to verify). */
    public const ZONE_EXISTS = [1061];

    /** "Record already exists" / "identical record already exists" (to verify). */
    public const RECORD_EXISTS = [81053, 81057, 81058];

    /** "Could not route", "invalid zone identifier", "record not found" (to verify). */
    public const NOT_FOUND = [1001, 7000, 7003, 81044];

    /**
     * The failure of a non-2xx answer or of a 2xx answer with `success: false`.
     *
     * @param list<int> $codes the envelope's numeric error codes
     */
    public static function map(int $status, array $codes, ?int $retryAfter = null): DnsKitException
    {
        return match (true) {
            $status === 429                                                              => new DnsRateLimitedException($retryAfter),
            $status >= 500                                                               => new DnsProviderUnavailableException(DnsProviderUnavailableException::SERVER, $status),
            $status === 401                                                              => new DnsAuthenticationException(),
            $status === 403                                                              => new DnsScopeMissingException(null, $codes),
            $status === 404 || self::any($codes, self::NOT_FOUND)                        => new DnsNotFoundException(),
            self::any($codes, self::ZONE_EXISTS), self::any($codes, self::RECORD_EXISTS) => new DnsAlreadyExistsException(),
            self::any($codes, self::AUTHENTICATION)                                      => new DnsAuthenticationException(),
            in_array($status, [400, 409, 422], true)                                     => new DnsValidationException('provider_refused', $codes),
            default                                                                      => new DnsProviderResponseException($codes, $status, DnsProviderResponseException::PROVIDER_REFUSED),
        };
    }

    /**
     * Whether a list holds one of the codes.
     *
     * @param list<int> $codes
     * @param list<int> $wanted
     */
    private static function any(array $codes, array $wanted): bool
    {
        return array_intersect($codes, $wanted) !== [];
    }
}
