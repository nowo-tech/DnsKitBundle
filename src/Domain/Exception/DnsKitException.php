<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Exception;

use RuntimeException;

/**
 * Base of every failure the kit throws on purpose (contract section 5.4). Messages are static English text: never a
 * token, a provider message or a provider body. {@see self::errorCode()} is the stable `DNS_0xx` code and
 * {@see self::httpStatus()} the status a host should answer with; {@see self::translationKey()} names the hint in the
 * `NowoDnsKitBundle` translation domain.
 */
abstract class DnsKitException extends RuntimeException
{
    /**
     * @param string $message a static message
     */
    public function __construct(string $message)
    {
        parent::__construct($message);
    }

    /**
     * The stable error code (`DNS_001` .. `DNS_015`).
     */
    abstract public function errorCode(): string;

    /**
     * The HTTP status a host should answer with.
     */
    abstract public function httpStatus(): int;

    /**
     * Whether a later retry of the same call may succeed (rate limit, provider down, key not loaded).
     */
    public function isTransient(): bool
    {
        return false;
    }

    /**
     * The translation key of the user-facing hint (`error.<code>`).
     */
    public function translationKey(): string
    {
        return 'error.' . $this->errorCode();
    }

    /**
     * Rebuilds the failure a stored write-log outcome recorded (idempotent replay, contract section 11.2): the class
     * of the code, with its static message. An unknown code gives a provider response failure.
     */
    public static function fromCode(string $code): self
    {
        return match ($code) {
            DnsValidationException::CODE            => new DnsValidationException(),
            DnsNotFoundException::CODE              => new DnsNotFoundException(),
            DnsAccessDeniedException::CODE          => new DnsAccessDeniedException(),
            DnsAuthenticationException::CODE        => new DnsAuthenticationException(),
            DnsScopeMissingException::CODE          => new DnsScopeMissingException(),
            DnsAlreadyExistsException::CODE         => new DnsAlreadyExistsException(),
            ZoneDeletionNotConfirmedException::CODE => new ZoneDeletionNotConfirmedException(),
            DnsLimitExceededException::CODE         => new DnsLimitExceededException(),
            default                                 => new DnsProviderResponseException(),
        };
    }
}
