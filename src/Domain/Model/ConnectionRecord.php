<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Model;

use DateTimeImmutable;
use Nowo\DnsKitBundle\Domain\Dto\ConnectionView;
use Nowo\DnsKitBundle\Domain\Dto\ProviderAccount;
use Nowo\DnsKitBundle\Domain\Dto\TokenCheck;
use Nowo\DnsKitBundle\Domain\Enum\ConnectionStatus;
use Nowo\DnsKitBundle\Domain\Enum\DnsScope;
use Nowo\DnsKitBundle\Domain\Enum\ScopeState;
use Nowo\DnsKitBundle\Domain\Enum\TokenStatus;
use Nowo\DnsKitBundle\Domain\Value\ActorRef;
use Nowo\DnsKitBundle\Domain\Value\ConnectionId;
use Nowo\DnsKitBundle\Domain\Value\ConnectionLabel;
use Nowo\DnsKitBundle\Domain\Value\ProviderKey;
use Nowo\DnsKitBundle\Domain\Value\SealedSecret;
use Nowo\DnsKitBundle\Domain\Value\TenantRef;

use function array_slice;

/**
 * A stored connection (table `<prefix>dns_connection`, contract section 6.2): the tenant's label, the sealed token
 * and its last four characters, the last check (status, expiry, scopes, accounts) and the row version. Immutable:
 * every change returns a copy. The sealed value is never shown ({@see ConnectionView}).
 */
final readonly class ConnectionRecord
{
    /** Most accounts kept from a check. */
    public const MAX_ACCOUNTS = 50;

    /**
     * @param array<string, ScopeState> $scopes key: {@see DnsScope} value
     * @param list<ProviderAccount> $accounts
     */
    public function __construct(
        public ConnectionId $id,
        public TenantRef $tenant,
        public ProviderKey $provider,
        public ConnectionLabel $label,
        public SealedSecret $sealedToken,
        public string $tokenLast4,
        public ?string $providerTokenId,
        public TokenStatus $tokenStatus,
        public ?DateTimeImmutable $tokenExpiresOn,
        public array $scopes,
        public array $accounts,
        public ?DateTimeImmutable $checkedAt,
        public ConnectionStatus $status,
        public ?ActorRef $createdBy,
        public DateTimeImmutable $createdAt,
        public ?ActorRef $updatedBy,
        public DateTimeImmutable $updatedAt,
        public int $version = 1,
    ) {
    }

    /**
     * A new connection from a successful check.
     */
    public static function create(ConnectionId $id, TenantRef $tenant, ProviderKey $provider, ConnectionLabel $label, SealedSecret $sealed, string $last4, TokenCheck $check, ?ActorRef $actor, DateTimeImmutable $now): self
    {
        return new self($id, $tenant, $provider, $label, $sealed, $last4, $check->providerTokenId, $check->status, $check->expiresOn, $check->scopes, array_slice($check->accounts, 0, self::MAX_ACCOUNTS), $check->checkedAt, ConnectionStatus::Active, $actor, $now, $actor, $now);
    }

    /**
     * A copy with a new token (re-checked) and the next version.
     */
    public function withToken(SealedSecret $sealed, string $last4, TokenCheck $check, ?ActorRef $actor, DateTimeImmutable $now): self
    {
        return new self($this->id, $this->tenant, $this->provider, $this->label, $sealed, $last4, $check->providerTokenId, $check->status, $check->expiresOn, $check->scopes, array_slice($check->accounts, 0, self::MAX_ACCOUNTS), $check->checkedAt, ConnectionStatus::Active, $this->createdBy, $this->createdAt, $actor, $now, $this->version + 1);
    }

    /**
     * A copy re-sealed under another key (rotation; same token, next version).
     */
    public function withSealed(SealedSecret $sealed, DateTimeImmutable $now): self
    {
        return new self($this->id, $this->tenant, $this->provider, $this->label, $sealed, $this->tokenLast4, $this->providerTokenId, $this->tokenStatus, $this->tokenExpiresOn, $this->scopes, $this->accounts, $this->checkedAt, $this->status, $this->createdBy, $this->createdAt, $this->updatedBy, $now, $this->version + 1);
    }

    /**
     * A copy with a new label and the next version.
     */
    public function withLabel(ConnectionLabel $label, ?ActorRef $actor, DateTimeImmutable $now): self
    {
        return new self($this->id, $this->tenant, $this->provider, $label, $this->sealedToken, $this->tokenLast4, $this->providerTokenId, $this->tokenStatus, $this->tokenExpiresOn, $this->scopes, $this->accounts, $this->checkedAt, $this->status, $this->createdBy, $this->createdAt, $actor, $now, $this->version + 1);
    }

    /**
     * Whether writes may use the connection.
     */
    public function isActive(): bool
    {
        return $this->status === ConnectionStatus::Active;
    }

    /**
     * The state of one scope (Unknown when absent).
     */
    public function scope(DnsScope $scope): ScopeState
    {
        return $this->scopes[$scope->value] ?? ScopeState::Unknown;
    }
}
