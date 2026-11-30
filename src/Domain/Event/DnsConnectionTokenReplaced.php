<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Event;

use DateTimeImmutable;
use Nowo\DnsKitBundle\Domain\Enum\DnsAction;
use Nowo\DnsKitBundle\Domain\Value\ActorRef;
use Nowo\DnsKitBundle\Domain\Value\ConnectionId;
use Nowo\DnsKitBundle\Domain\Value\ProviderKey;
use Nowo\DnsKitBundle\Domain\Value\TenantRef;

/**
 * A connection's token was replaced (checked first).
 */
final readonly class DnsConnectionTokenReplaced implements DnsEvent
{
    use DnsEventFields;

    /** The action. */
    public const ACTION = DnsAction::TokenReplaced;

    /**
     * Holds the event.
     */
    public function __construct(
        public TenantRef $tenant,
        public ?ActorRef $actor,
        public ConnectionId $connection,
        public DateTimeImmutable $occurredAt,
        public ProviderKey $provider,
        public string $previousLast4,
        public string $newLast4,
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function auditKey(): string
    {
        return 'dns.connection.token_replaced';
    }

    /**
     * {@inheritDoc}
     */
    public function auditFields(): array
    {
        return ['action' => self::ACTION->value, 'provider' => $this->provider->value, 'previous_last4' => $this->previousLast4, 'new_last4' => $this->newLast4];
    }
}
