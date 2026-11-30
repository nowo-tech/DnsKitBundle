<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Value;

use Nowo\DnsKitBundle\Domain\Exception\DnsValidationException;

use function preg_match;

/**
 * The key of a provider adapter (`cloudflare`).
 */
final readonly class ProviderKey
{
    /** The pattern (anchored, `/D`). */
    public const PATTERN = '/\A[a-z][a-z0-9_]{0,31}\z/D';

    /** The Cloudflare adapter. */
    public const CLOUDFLARE = 'cloudflare';

    /**
     * @throws DnsValidationException
     */
    public function __construct(public string $value)
    {
        if (preg_match(self::PATTERN, $value) !== 1) {
            throw new DnsValidationException('provider_invalid');
        }
    }
}
