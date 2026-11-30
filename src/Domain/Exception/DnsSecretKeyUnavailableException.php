<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Exception;

/**
 * The key a sealed token names is not configured, or the secret box cannot use its key (`DNS_014`, 500; 0.1.0
 * addition, CrmKit audit ZAM-D2): a configuration problem, never taken for a bad value, so the connection is not
 * marked invalid. `keyId` is the key id (not secret).
 */
final class DnsSecretKeyUnavailableException extends DnsKitException
{
    /** The stable error code. */
    public const CODE = 'DNS_014';

    /**
     * @param string $keyId the key id the value or the box names
     */
    public function __construct(public readonly string $keyId = '')
    {
        parent::__construct('The DNS kit secret key is not available.');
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

    /**
     * {@inheritDoc}
     */
    public function isTransient(): bool
    {
        return true;
    }
}
