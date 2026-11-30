<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Dto;

use DateTimeImmutable;
use Nowo\DnsKitBundle\Domain\Enum\ConnectionStatus;
use Nowo\DnsKitBundle\Domain\Enum\ScopeState;
use Nowo\DnsKitBundle\Domain\Enum\TokenStatus;
use Nowo\DnsKitBundle\Domain\Model\ConnectionRecord;
use Nowo\DnsKitBundle\Domain\Value\ConnectionId;
use Nowo\DnsKitBundle\Domain\Value\ProviderKey;

/**
 * What a host may show about a connection (contract section 8): **no token, no sealed value, no key id**; only the
 * last four characters of the token.
 */
final readonly class ConnectionView
{
    /**
     * @param array<string, ScopeState> $scopes
     * @param list<ProviderAccount> $accounts
     */
    public function __construct(
        public ConnectionId $id,
        public string $label,
        public ProviderKey $provider,
        public string $tokenLast4,
        public TokenStatus $tokenStatus,
        public ?DateTimeImmutable $tokenExpiresOn,
        public array $scopes,
        public array $accounts,
        public ?DateTimeImmutable $checkedAt,
        public ConnectionStatus $status,
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $updatedAt,
        public int $version,
    ) {
    }

    /**
     * The view of a stored connection.
     */
    public static function of(ConnectionRecord $record): self
    {
        return new self(
            $record->id,
            $record->label->value,
            $record->provider,
            $record->tokenLast4,
            $record->tokenStatus,
            $record->tokenExpiresOn,
            $record->scopes,
            $record->accounts,
            $record->checkedAt,
            $record->status,
            $record->createdAt,
            $record->updatedAt,
            $record->version,
        );
    }
}
