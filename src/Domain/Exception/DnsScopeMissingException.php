<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Exception;

use Nowo\DnsKitBundle\Domain\Enum\DnsScope;

/**
 * The provider answered 403 for a permission the token lacks (`DNS_005`, 403). `scope` names the missing
 * {@see DnsScope} when the call tells it (a write flips that scope to Missing on the connection, Q-DNS-7).
 */
final class DnsScopeMissingException extends DnsKitException
{
    /** The stable error code. */
    public const CODE = 'DNS_005';

    /**
     * @param DnsScope|null $scope the missing scope, when known
     * @param list<int> $providerCodes the provider's numeric error codes
     */
    public function __construct(public readonly ?DnsScope $scope = null, public readonly array $providerCodes = [])
    {
        parent::__construct('The provider token lacks a permission for this call.');
    }

    /**
     * A copy naming the scope the failed call needed.
     */
    public function withScope(DnsScope $scope): self
    {
        return new self($scope, $this->providerCodes);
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
        return 403;
    }
}
