<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Exception;

/**
 * The token is invalid, expired, disabled or revoked; the connection is marked invalid and needs a new token.
 */
final class DnsAuthenticationException extends DnsKitException
{
    /** The stable error code. */
    public const CODE = 'DNS_004';

    /**
     * @param string $message a static message
     */
    public function __construct(string $message = 'The provider token is invalid, expired, disabled or revoked.')
    {
        parent::__construct($message);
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
}
