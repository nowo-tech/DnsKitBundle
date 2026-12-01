<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Application;

use Nowo\DnsKitBundle\Domain\Dto\DnsCommandContext;
use Nowo\DnsKitBundle\Domain\Dto\PageRequest;
use Nowo\DnsKitBundle\Domain\Dto\RecordFilter;
use Nowo\DnsKitBundle\Domain\Dto\SnapshotPage;
use Nowo\DnsKitBundle\Domain\Dto\ZoneFilter;
use Nowo\DnsKitBundle\Domain\Dto\ZoneSnapshotView;
use Nowo\DnsKitBundle\Domain\Enum\ConnectionStatus;
use Nowo\DnsKitBundle\Domain\Enum\DnsPermission;
use Nowo\DnsKitBundle\Domain\Exception\DnsNotFoundException;
use Nowo\DnsKitBundle\Domain\Model\ConnectionRecord;
use Nowo\DnsKitBundle\Domain\Port\DnsConnectionStoreInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsSnapshotStoreInterface;
use Nowo\DnsKitBundle\Domain\Value\ConnectionId;
use Nowo\DnsKitBundle\Domain\Value\DnsSubjectRef;
use Nowo\DnsKitBundle\Domain\Value\ZoneSnapshotId;
use Psr\Clock\ClockInterface;

/**
 * {@see DnsSnapshotReaderInterface}: the guard first (`View`, the tenant gate), then tenant-scoped reads of the
 * snapshot. A zone is checked again with its connection and provider id as the subject, so a per-object checker sees
 * what is shown. Stateless.
 */
final readonly class DnsSnapshotReader implements DnsSnapshotReaderInterface
{
    /**
     * Wires the collaborators.
     */
    public function __construct(
        private DnsKitGuard $guard,
        private DnsSnapshotStoreInterface $snapshot,
        private DnsConnectionStoreInterface $connections,
        private ClockInterface $clock,
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function zones(DnsCommandContext $context, ZoneFilter $filter = new ZoneFilter(), PageRequest $page = new PageRequest()): SnapshotPage
    {
        $this->guard->authorize($context, DnsPermission::View, $filter->connection instanceof ConnectionId ? new DnsSubjectRef($filter->connection) : null);

        return $this->snapshot->zones($context->tenant, $filter, $page, $this->clock->now());
    }

    /**
     * {@inheritDoc}
     */
    public function zone(DnsCommandContext $context, ZoneSnapshotId $zone): ZoneSnapshotView
    {
        $this->guard->authorize($context, DnsPermission::View);
        $view = $this->snapshot->zone($context->tenant, $zone) ?? throw new DnsNotFoundException();
        $this->guard->authorize($context, DnsPermission::View, new DnsSubjectRef($view->connection, $view->providerZoneId));

        return $view;
    }

    /**
     * {@inheritDoc}
     */
    public function records(DnsCommandContext $context, ZoneSnapshotId $zone, RecordFilter $filter = new RecordFilter(), PageRequest $page = new PageRequest()): SnapshotPage
    {
        $this->zone($context, $zone);

        return $this->snapshot->records($context->tenant, $zone, $filter, $page);
    }

    /**
     * {@inheritDoc}
     */
    public function connectionStates(DnsCommandContext $context): array
    {
        $this->guard->authorize($context, DnsPermission::View);
        $live = [];
        foreach ($this->connections->listByTenant($context->tenant) as $record) {
            if ($record->status !== ConnectionStatus::Removing) {
                $live[$record->id->value] = $record;
            }
        }
        $states = [];
        foreach ($this->snapshot->states($context->tenant) as $state) {
            if (($live[$state->connection->value] ?? null) instanceof ConnectionRecord) {
                $states[$state->connection->value] = $state;
            }
        }

        return $states;
    }
}
