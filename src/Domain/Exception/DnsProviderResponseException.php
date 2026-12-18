<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Exception;

/**
 * A permanent provider failure (`DNS_009`, 502): a malformed envelope, a body over the size cap, `success: false`
 * with an unmapped code, or an object of a single-object answer the adapter cannot read. Only the provider's numeric
 * codes, the HTTP status and a static {@see self::$reason} are kept, never its text.
 */
final class DnsProviderResponseException extends DnsKitException
{
    /** The stable error code. */
    public const CODE = 'DNS_009';

    /** The body is not a JSON object envelope. */
    public const ENVELOPE_INVALID = 'envelope_invalid';

    /** The body is over `outbound.max_response_bytes`. */
    public const BODY_TOO_LARGE = 'body_too_large';

    /** `success: false` (or a status) with codes the kit does not map. */
    public const PROVIDER_REFUSED = 'provider_refused';

    /** The `result` (or an object in it) has a shape the adapter cannot read. */
    public const RESULT_INVALID = 'result_invalid';

    /** An unexpected failure that is not the kit's (recorded by the refresh; the original class is logged). */
    public const UNEXPECTED = 'unexpected_failure';

    /**
     * @param list<int> $providerCodes the provider's numeric error codes
     * @param int $status the HTTP status, 0 when unknown
     * @param string $reason a static machine key (one of the constants; '' when the thrower did not say, before 0.3.1)
     */
    public function __construct(public readonly array $providerCodes = [], public readonly int $status = 0, public readonly string $reason = '')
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
