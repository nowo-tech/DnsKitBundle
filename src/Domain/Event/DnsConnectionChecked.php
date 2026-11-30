<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Event;

use DateTimeImmutable;
use Nowo\DnsKitBundle\Domain\Enum\DnsAction;
use Nowo\DnsKitBundle\Domain\Enum\ScopeState;
use Nowo\DnsKitBundle\Domain\Enum\TokenStatus;
use Nowo\DnsKitBundle\Domain\Value\ActorRef;
use Nowo\DnsKitBundle\Domain\Value\ConnectionId;
use Nowo\DnsKitBundle\Domain\Value\ProviderKey;
use Nowo\DnsKitBundle\Domain\Value\TenantRef;

/**
 * A stored connection's token was checked again: its status and the scope states.
 */
final readonly class DnsConnectionChecked implements DnsEvent
{
    use DnsEventFields;

    /** The action. */
    public const ACTION = DnsAction::ConnectionChecked;

    /**
     * @param array<string, ScopeState> $scopes
     */
    public function __construct(
        public TenantRef $tenant,
        public ?ActorRef $actor,
        public ConnectionId $connection,
        public DateTimeImmutable $occurredAt,
        public ProviderKey $provider,
        public TokenStatus $tokenStatus,
        public array $scopes,
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function auditKey(): string
    {
        return 'dns.connection.checked';
    }

    /**
     * {@inheritDoc}
     */
    public function auditFields(): array
    {
        $scopes = [];
        foreach ($this->scopes as $scope => $state) {
            $scopes[$scope] = $state->value;
        }

        return ['action' => self::ACTION->value, 'provider' => $this->provider->value, 'token_status' => $this->tokenStatus->value, 'scopes' => $scopes];
    }
}
