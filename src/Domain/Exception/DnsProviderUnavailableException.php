<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Exception;

/**
 * A transient provider failure (`DNS_008`, 502): a 5xx, a timeout, a transport or DNS failure, an outbound guard
 * refusal, a redirect, or the outbound kill switch. `reason` is one of the constants; `status` the HTTP status when
 * an answer arrived.
 */
final class DnsProviderUnavailableException extends DnsKitException
{
    /** The stable error code. */
    public const CODE = 'DNS_008';

    /** A 5xx answer. */
    public const SERVER = 'server_error';

    /** A transport failure or a timeout. */
    public const TRANSPORT = 'transport';

    /** The outbound URL guard refused the address. */
    public const GUARD_REFUSED = 'guard_refused';

    /** A 3xx answer (redirects are never followed). */
    public const REDIRECT = 'redirect';

    /** `outbound.enabled: false`. */
    public const OUTBOUND_DISABLED = 'outbound_disabled';

    /**
     * @param string $reason one of the constants
     * @param int $status the HTTP status, 0 when no answer arrived
     */
    public function __construct(public readonly string $reason = self::TRANSPORT, public readonly int $status = 0)
    {
        parent::__construct('The DNS provider is not reachable right now (' . $reason . ').');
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

    /**
     * {@inheritDoc}
     */
    public function isTransient(): bool
    {
        return $this->reason !== self::OUTBOUND_DISABLED;
    }
}
