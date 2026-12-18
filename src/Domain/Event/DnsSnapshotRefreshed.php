<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Event;

use DateTimeImmutable;
use Nowo\DnsKitBundle\Domain\Dto\SnapshotWarning;
use Nowo\DnsKitBundle\Domain\Enum\DnsAction;
use Nowo\DnsKitBundle\Domain\Value\ActorRef;
use Nowo\DnsKitBundle\Domain\Value\ConnectionId;
use Nowo\DnsKitBundle\Domain\Value\TenantRef;

/**
 * A refresh run finished (contract section 13, 0.2.0): zone and record counts of the snapshot, what the run added,
 * changed and removed, and its duration. Dispatched after the run's last unit; not an audit entry (it changes
 * nothing at the provider).
 */
final readonly class DnsSnapshotRefreshed implements DnsEvent
{
    use DnsEventFields;

    /** The action. */
    public const ACTION = DnsAction::SnapshotRefreshed;

    /**
     * Holds the event.
     *
     * @param list<SnapshotWarning> $warnings what the run left out without failing (0.3.1; codes, types and counts)
     */
    public function __construct(
        public TenantRef $tenant,
        public ?ActorRef $actor,
        public ConnectionId $connection,
        public DateTimeImmutable $occurredAt,
        public int $zoneCount,
        public int $recordCount,
        public int $added,
        public int $changed,
        public int $removed,
        public int $durationMs,
        public array $warnings = [],
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function auditKey(): string
    {
        return 'dns.snapshot.refreshed';
    }

    /**
     * {@inheritDoc}
     */
    public function auditFields(): array
    {
        return ['action' => self::ACTION->value, 'zone_count' => $this->zoneCount, 'record_count' => $this->recordCount, 'added' => $this->added, 'changed' => $this->changed, 'removed' => $this->removed, 'duration_ms' => $this->durationMs];
    }
}
