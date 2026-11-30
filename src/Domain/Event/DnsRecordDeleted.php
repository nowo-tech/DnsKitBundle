<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Event;

use DateTimeImmutable;
use Nowo\DnsKitBundle\Domain\Dto\DnsRecordValues;
use Nowo\DnsKitBundle\Domain\Enum\DnsAction;
use Nowo\DnsKitBundle\Domain\Enum\RecordType;
use Nowo\DnsKitBundle\Domain\Value\ActorRef;
use Nowo\DnsKitBundle\Domain\Value\ConnectionId;
use Nowo\DnsKitBundle\Domain\Value\ProviderRecordId;
use Nowo\DnsKitBundle\Domain\Value\ProviderZoneId;
use Nowo\DnsKitBundle\Domain\Value\RecordName;
use Nowo\DnsKitBundle\Domain\Value\TenantRef;

/**
 * A record was deleted (or was already gone): its previous values (TXT fingerprinted) when known.
 */
final readonly class DnsRecordDeleted implements DnsEvent
{
    use DnsEventFields;

    /** The action. */
    public const ACTION = DnsAction::RecordDeleted;

    /**
     * Holds the event.
     */
    public function __construct(
        public TenantRef $tenant,
        public ?ActorRef $actor,
        public ConnectionId $connection,
        public DateTimeImmutable $occurredAt,
        public ProviderZoneId $zoneId,
        public ProviderRecordId $recordId,
        public RecordType $recordType,
        public RecordName $recordName,
        public ?DnsRecordValues $previous,
        public bool $alreadyGone,
        public bool $snapshotSynced,
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function auditKey(): string
    {
        return 'dns.record.deleted';
    }

    /**
     * {@inheritDoc}
     */
    public function auditFields(): array
    {
        return ['action' => self::ACTION->value, 'zone_id' => $this->zoneId->value, 'record_id' => $this->recordId->value, 'record_type' => $this->recordType->value, 'record_name' => $this->recordName->value, 'previous' => $this->previous?->toArray(), 'already_gone' => $this->alreadyGone, 'snapshot_synced' => $this->snapshotSynced];
    }
}
