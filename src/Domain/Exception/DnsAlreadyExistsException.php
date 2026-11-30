<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Exception;

/**
 * The zone already exists elsewhere, or an identical record exists that the idempotent mapping could not match (contract section 11.2).
 */
final class DnsAlreadyExistsException extends DnsKitException
{
    /** The stable error code. */
    public const CODE = 'DNS_007';

    /**
     * @param string $message a static message
     */
    public function __construct(string $message = 'The zone or record already exists and is not the one requested.')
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
        return 409;
    }
}
