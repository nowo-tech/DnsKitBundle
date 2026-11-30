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
 * A zone was created (or found already there by an idempotent retry): its id, name and assigned name servers.
 * `snapshotSynced` tells whether the bundle's unit committed (in 0.1.0: the write-log row).
 */
final readonly class DnsZoneCreated implements DnsEvent
{
    use DnsEventFields;

    /** The action. */
    public const ACTION = DnsAction::ZoneCreated;

    /**
     * @param list<string> $nameServers
     */
    public function __construct(
        public TenantRef $tenant,
        public ?ActorRef $actor,
        public ConnectionId $connection,
        public DateTimeImmutable $occurredAt,
        public ProviderZoneId $zoneId,
        public ZoneName $zoneName,
        public array $nameServers,
        public bool $alreadyExisted,
        public bool $snapshotSynced,
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function auditKey(): string
    {
        return 'dns.zone.created';
    }

    /**
     * {@inheritDoc}
     */
    public function auditFields(): array
    {
        return ['action' => self::ACTION->value, 'zone_id' => $this->zoneId->value, 'zone_name' => $this->zoneName->value, 'name_servers' => $this->nameServers, 'already_existed' => $this->alreadyExisted, 'snapshot_synced' => $this->snapshotSynced];
    }
}
