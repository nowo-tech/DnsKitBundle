<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Exception;

/**
 * Another request holds the same idempotency key and has not finished yet (0.1.0 addition to contract section 11.2).
 */
final class DnsWriteInProgressException extends DnsKitException
{
    /** The stable error code. */
    public const CODE = 'DNS_015';

    /**
     * @param string $message a static message
     */
    public function __construct(string $message = 'A write with the same idempotency key is still in progress; retry later.')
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
