<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Exception;

/**
 * A permanent provider failure (`DNS_009`, 502): a malformed envelope, a body over the size cap, or `success: false`
 * with an unmapped code. Only the provider's numeric codes and the HTTP status are kept, never its text.
 */
final class DnsProviderResponseException extends DnsKitException
{
    /** The stable error code. */
    public const CODE = 'DNS_009';

    /**
     * @param list<int> $providerCodes the provider's numeric error codes
     * @param int $status the HTTP status, 0 when unknown
     */
    public function __construct(public readonly array $providerCodes = [], public readonly int $status = 0)
    {
        parent::__construct('The DNS provider sent an unexpected answer.');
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
        return 502;
    }
}
