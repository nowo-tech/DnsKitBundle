<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Exception;

/**
 * The access checker or the tenant gate denied the call (`DNS_003`, 403). `reason` is `permission` or `plan` (the
 * gate: Beacon renders "not included in your plan").
 */
final class DnsAccessDeniedException extends DnsKitException
{
    /** The stable error code. */
    public const CODE = 'DNS_003';

    /** The access checker denied the permission. */
    public const PERMISSION = 'permission';

    /** The tenant gate (plan module) is off. */
    public const PLAN = 'plan';

    /**
     * @param string $reason {@see self::PERMISSION} or {@see self::PLAN}
     */
    public function __construct(public readonly string $reason = self::PERMISSION)
    {
        parent::__construct($reason === self::PLAN ? 'DNS management is not enabled for this tenant.' : 'Access to DNS management was denied.');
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

    /**
     * `error.DNS_003_plan` for the gate, else `error.DNS_003`.
     */
    public function translationKey(): string
    {
        return $this->reason === self::PLAN ? 'error.DNS_003_plan' : 'error.DNS_003';
    }
}
