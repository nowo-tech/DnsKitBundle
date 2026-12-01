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

use function array_map;

/**
 * {@see DnsSnapshotReaderInterface}: the guard first (`View`, the tenant gate), then tenant-scoped reads of the
 * snapshot, filtered per object (audit ZFY-F1): connections a person may not view are excluded in the query (exact
 * totals); zones and records of a page are checked one by one (the access-check chain down to the record), so a row a
 * listener denies is never shown — such rows still count in `total`, so a page may hold fewer rows than its size.
 * Stateless.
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
        // Connection-level denies are applied in the query (exact totals); zone-level denies on the page's rows.
        $visible = array_map(static fn (ConnectionRecord $record): ConnectionId => $record->id, $this->visibleConnections($context));
        $found   = $this->snapshot->zones($context->tenant, $filter->onlyConnections($visible), $page, $this->clock->now());
        $items   = [];
        foreach ($found->items as $zone) {
            if ($this->guard->permits($context, DnsPermission::View, new DnsSubjectRef($zone->connection, $zone->providerZoneId))) {
                $items[] = $zone;
            }
        }

        return new SnapshotPage($items, $found->total, $found->request);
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
        $view  = $this->zone($context, $zone);
        $found = $this->snapshot->records($context->tenant, $zone, $filter, $page);
        $items = [];
        foreach ($found->items as $record) {
            // RECORD_ACCESS_CHECK per row of the page (at most PageRequest::MAX_PER_PAGE checks).
            if ($this->guard->permits($context, DnsPermission::View, new DnsSubjectRef($view->connection, $view->providerZoneId, $record->providerRecordId))) {
                $items[] = $record;
            }
        }

        return new SnapshotPage($items, $found->total, $found->request);
    }

    /**
     * {@inheritDoc}
     */
    public function connectionStates(DnsCommandContext $context): array
    {
        $this->guard->authorize($context, DnsPermission::View);
        $live = [];
        foreach ($this->visibleConnections($context) as $record) {
            $live[$record->id->value] = $record;
        }
        $states = [];
        foreach ($this->snapshot->states($context->tenant) as $state) {
            if (($live[$state->connection->value] ?? null) instanceof ConnectionRecord) {
                $states[$state->connection->value] = $state;
            }
        }

        return $states;
    }

    /**
     * The tenant's connections the context may view (not being removed).
     *
     * @return list<ConnectionRecord>
     */
    private function visibleConnections(DnsCommandContext $context): array
    {
        $visible = [];
        foreach ($this->connections->listByTenant($context->tenant) as $record) {
            if ($record->status !== ConnectionStatus::Removing && $this->guard->permits($context, DnsPermission::View, new DnsSubjectRef($record->id))) {
                $visible[] = $record;
            }
        }

        return $visible;
    }
}
