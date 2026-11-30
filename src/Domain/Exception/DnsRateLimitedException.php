<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Exception;

/**
 * The provider answered 429 after the allowed retries (`DNS_006`, 429). A web request never waits: the host answers
 * 429 with `Retry-After: retryAfterSeconds` when it is known.
 */
final class DnsRateLimitedException extends DnsKitException
{
    /** The stable error code. */
    public const CODE = 'DNS_006';

    /**
     * @param int|null $retryAfterSeconds the provider's `Retry-After`, when it sent a valid one
     */
    public function __construct(public readonly ?int $retryAfterSeconds = null)
    {
        parent::__construct('The DNS provider rate limit was reached; retry later.');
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
        return 429;
    }

    /**
     * {@inheritDoc}
     */
    public function isTransient(): bool
    {
        return true;
    }
}
