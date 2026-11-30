<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Event;

use DateTimeImmutable;
use Nowo\DnsKitBundle\Domain\Enum\DnsAction;
use Nowo\DnsKitBundle\Domain\Value\ActorRef;
use Nowo\DnsKitBundle\Domain\Value\ConnectionId;
use Nowo\DnsKitBundle\Domain\Value\ProviderZoneId;
use Nowo\DnsKitBundle\Domain\Value\TenantRef;
use Nowo\DnsKitBundle\Domain\Value\ZoneName;

/**
 * A zone was deleted (or was already gone). `recordCountAtDeletion` is null in 0.1.0 (no snapshot yet).
 */
final readonly class DnsZoneDeleted implements DnsEvent
{
    use DnsEventFields;

    /** The action. */
    public const ACTION = DnsAction::ZoneDeleted;

    /**
     * Holds the event.
     */
    public function __construct(
        public TenantRef $tenant,
        public ?ActorRef $actor,
        public ConnectionId $connection,
        public DateTimeImmutable $occurredAt,
        public ProviderZoneId $zoneId,
        public ZoneName $zoneName,
        public ?int $recordCountAtDeletion,
        public bool $alreadyGone,
        public bool $snapshotSynced,
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function auditKey(): string
    {
        return 'dns.zone.deleted';
    }

    /**
     * {@inheritDoc}
     */
    public function auditFields(): array
    {
        return ['action' => self::ACTION->value, 'zone_id' => $this->zoneId->value, 'zone_name' => $this->zoneName->value, 'record_count_at_deletion' => $this->recordCountAtDeletion, 'already_gone' => $this->alreadyGone, 'snapshot_synced' => $this->snapshotSynced];
    }
}
