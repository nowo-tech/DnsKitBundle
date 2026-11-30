<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Exception;

/**
 * A configured cap was reached (connections per tenant).
 */
final class DnsLimitExceededException extends DnsKitException
{
    /** The stable error code. */
    public const CODE = 'DNS_012';

    /**
     * @param string $message a static message
     */
    public function __construct(string $message = 'A DNS kit limit was reached.')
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
