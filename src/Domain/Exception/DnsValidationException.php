<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Exception;

/**
 * A bad value object or input, or a provider 400 with a mapped validation code (`DNS_001`, 422). `reason` is a
 * static machine key (for example `token_global_key`, `label_duplicate`, `ttl_out_of_range`) that a host can
 * translate (`error.reason.<reason>` in the `NowoDnsKitBundle` domain); it never holds the rejected value.
 */
final class DnsValidationException extends DnsKitException
{
    /** The stable error code. */
    public const CODE = 'DNS_001';

    /**
     * @param string $reason a static machine key (`^[a-z0-9_]{1,64}$`)
     * @param list<int> $providerCodes the provider's numeric error codes, when the provider refused the value
     */
    public function __construct(public readonly string $reason = 'invalid', public readonly array $providerCodes = [])
    {
        parent::__construct('A DNS kit value is invalid (' . $reason . ').');
    }

    /**
     * {@inheritDoc}
     */
    public function errorCode(): string
    {
        return self::CODE;
    }

    /**
     * {@inheritDoc}
     */
    public function httpStatus(): int
    {
        return 422;
    }

    /**
     * `error.reason.<reason>`.
     */
    public function translationKey(): string
    {
        return 'error.reason.' . $this->reason;
    }
}
