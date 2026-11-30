<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Exception;

/**
 * A version mismatch: the connection (or, from 0.2.0, the snapshot row) changed since the form was read.
 */
final class StaleDnsRecordException extends DnsKitException
{
    /** The stable error code. */
    public const CODE = 'DNS_010';

    /**
     * @param string $message a static message
     */
    public function __construct(string $message = 'The DNS data changed since it was read; reload and try again.')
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
