<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Dto;

use DateTimeImmutable;
use Nowo\DnsKitBundle\Domain\Enum\DnsScope;
use Nowo\DnsKitBundle\Domain\Enum\ScopeState;
use Nowo\DnsKitBundle\Domain\Enum\TokenStatus;

/**
 * The result of a token check (contract F1, Q-DNS-7): its status and validity window, the scopes the probes proved
 * (a scope that cannot be proven is Unknown, never Present) and the accounts it sees. Never holds the token.
 */
final readonly class TokenCheck
{
    /**
     * @param array<string, ScopeState> $scopes key: {@see DnsScope} value
     * @param list<ProviderAccount> $accounts
     */
    public function __construct(
        public TokenStatus $status,
        public ?string $providerTokenId,
        public ?DateTimeImmutable $expiresOn,
        public ?DateTimeImmutable $notBefore,
        public array $scopes,
        public array $accounts,
        public DateTimeImmutable $checkedAt,
    ) {
    }

    /**
     * A token the provider does not accept at all.
     */
    public static function invalid(DateTimeImmutable $checkedAt): self
    {
        return new self(TokenStatus::Invalid, null, null, null, self::unknownScopes(), [], $checkedAt);
    }

    /**
     * Every scope Unknown.
     *
     * @return array<string, ScopeState>
     */
    public static function unknownScopes(): array
    {
        $scopes = [];
        foreach (DnsScope::cases() as $scope) {
            $scopes[$scope->value] = ScopeState::Unknown;
        }

        return $scopes;
    }

    /**
     * The state of one scope (Unknown when absent).
     */
    public function scope(DnsScope $scope): ScopeState
    {
        return $this->scopes[$scope->value] ?? ScopeState::Unknown;
    }
}
