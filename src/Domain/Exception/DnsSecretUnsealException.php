<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Exception;

/**
 * A sealed token does not open: wrong key, tampering, or a value sealed for another tenant or connection
 * (`DNS_013`, 500). The connection is shown as "needs a new token".
 */
final class DnsSecretUnsealException extends DnsKitException
{
    /** The stable error code. */
    public const CODE = 'DNS_013';

    /**
     * Static message.
     */
    public function __construct()
    {
        parent::__construct('The stored provider token cannot be opened; replace the token.');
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
        return 500;
    }
}
