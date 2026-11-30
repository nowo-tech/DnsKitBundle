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
 * A connection was added (its token checked, sealed and stored).
 */
final readonly class DnsConnectionAdded implements DnsEvent
{
    use DnsEventFields;

    /** The action. */
    public const ACTION = DnsAction::ConnectionAdded;

    /**
     * Holds the event.
     */
    public function __construct(
        public TenantRef $tenant,
        public ?ActorRef $actor,
        public ConnectionId $connection,
        public DateTimeImmutable $occurredAt,
        public ProviderKey $provider,
        public string $tokenLast4,
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function auditKey(): string
    {
        return 'dns.connection.added';
    }

    /**
     * {@inheritDoc}
     */
    public function auditFields(): array
    {
        return ['action' => self::ACTION->value, 'provider' => $this->provider->value, 'token_last4' => $this->tokenLast4];
    }
}
