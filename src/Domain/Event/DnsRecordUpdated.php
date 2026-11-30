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
 * A record was changed: the new and previous values (TXT fingerprinted) and the changed fields.
 */
final readonly class DnsRecordUpdated implements DnsEvent
{
    use DnsEventFields;

    /** The action. */
    public const ACTION = DnsAction::RecordUpdated;

    /**
     * Holds the event.
     *
     * @param list<string> $changedFields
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
        public DnsRecordValues $values,
        public DnsRecordValues $previous,
        public array $changedFields,
        public bool $snapshotSynced,
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function auditKey(): string
    {
        return 'dns.record.updated';
    }

    /**
     * {@inheritDoc}
     */
    public function auditFields(): array
    {
        return ['action' => self::ACTION->value, 'zone_id' => $this->zoneId->value, 'record_id' => $this->recordId->value, 'record_type' => $this->recordType->value, 'record_name' => $this->recordName->value, 'values' => $this->values->toArray(), 'previous' => $this->previous->toArray(), 'changed_fields' => $this->changedFields, 'snapshot_synced' => $this->snapshotSynced];
    }
}
