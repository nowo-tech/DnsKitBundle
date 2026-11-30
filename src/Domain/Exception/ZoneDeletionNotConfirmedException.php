<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Exception;

/**
 * The typed zone name of a zone delete does not equal the provider's zone name (contract section 11.4); nothing was sent.
 */
final class ZoneDeletionNotConfirmedException extends DnsKitException
{
    /** The stable error code. */
    public const CODE = 'DNS_011';

    /**
     * @param string $message a static message
     */
    public function __construct(string $message = 'The typed zone name does not match the zone.')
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
