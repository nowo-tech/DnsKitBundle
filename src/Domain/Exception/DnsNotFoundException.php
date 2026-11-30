<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Exception;

/**
 * An unknown or foreign-tenant connection, zone or record, or a provider "not found": a foreign id is never told apart from a missing one (contract section 5.4).
 */
final class DnsNotFoundException extends DnsKitException
{
    /** The stable error code. */
    public const CODE = 'DNS_002';

    /**
     * @param string $message a static message
     */
    public function __construct(string $message = 'The DNS connection, zone or record was not found.')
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
        return 404;
    }
}
