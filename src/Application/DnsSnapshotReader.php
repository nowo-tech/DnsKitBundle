<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Application;

use Nowo\DnsKitBundle\Domain\Dto\DnsCommandContext;
use Nowo\DnsKitBundle\Domain\Dto\PageRequest;
use Nowo\DnsKitBundle\Domain\Dto\RecordFilter;
use Nowo\DnsKitBundle\Domain\Dto\RecordSnapshotView;
use Nowo\DnsKitBundle\Domain\Dto\SnapshotPage;
use Nowo\DnsKitBundle\Domain\Dto\ZoneFilter;
use Nowo\DnsKitBundle\Domain\Dto\ZoneSnapshotView;
use Nowo\DnsKitBundle\Domain\Enum\ConnectionStatus;
use Nowo\DnsKitBundle\Domain\Enum\DnsPermission;
use Nowo\DnsKitBundle\Domain\Enum\RecordType;
use Nowo\DnsKitBundle\Domain\Enum\ZoneStatus;
use Nowo\DnsKitBundle\Domain\Exception\DnsNotFoundException;
use Nowo\DnsKitBundle\Domain\Model\ConnectionRecord;
use Nowo\DnsKitBundle\Domain\Port\DnsConnectionStoreInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsSnapshotStoreInterface;
use Nowo\DnsKitBundle\Domain\Value\ConnectionId;
use Nowo\DnsKitBundle\Domain\Value\DnsSubjectRef;
use Nowo\DnsKitBundle\Domain\Value\ZoneSnapshotId;
use Psr\Clock\ClockInterface;

use function array_filter;
use function array_map;
use function array_slice;
use function array_values;
use function count;
use function intdiv;

/**
 * {@see DnsSnapshotReaderInterface}: the guard first (`View`, the tenant gate), then tenant-scoped reads of the
 * snapshot, filtered per object (audit ZFY-F1): connections a person may not view are excluded in the query (exact
 * totals); zones and records of a page are checked one by one (the access-check chain down to the record), so a row a
 * listener denies is never shown. Unfiltered, such rows still count in `total` (a page may hold fewer rows than its
 * size); with a narrowing filter (search, status, expiry, record type) the matches are checked first and `total`
 * counts only the permitted ones, so a total is never an oracle on the content of a hidden row (ZGB-L5). Such a filter
 * reads the matches only as far as the requested page needs, {@see self::SEARCH_SCAN} at most: past that the page
 * says `truncated` (refine the filter) and its total is a lower bound, never a count (ZGE-M1, ZGE-L1). A zone the person may not view is not found, like a
 * hidden connection (ZGB-I2). Stateless.
 */
final readonly class DnsSnapshotReader implements DnsSnapshotReaderInterface
{
    /** Matching rows a narrowing filter reads at most per request (bounded per-row checks); pages past them are cut. */
    public const SEARCH_SCAN = 2000;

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
        $this->guard->authorize($context, DnsPermission::View);
        // Connection-level denies are applied in the query (exact totals): a filter on a hidden connection lists
        // nothing, like a filter on an unknown one (ZGE-L2); zone-level denies on the rows.
        $visible  = array_map(static fn (ConnectionRecord $record): ConnectionId => $record->id, $this->visibleConnections($context));
        $filter   = $filter->onlyConnections($visible);
        $now      = $this->clock->now();
        $permits  = fn (ZoneSnapshotView $zone): bool => $this->guard->permits($context, DnsPermission::View, new DnsSubjectRef($zone->connection, $zone->providerZoneId));
        $narrowed = $filter->search !== '' || $filter->status instanceof ZoneStatus || $filter->expiringWithinDays !== null;

        return $this->filtered($narrowed && !$context->system, $page, fn (PageRequest $request): SnapshotPage => $this->snapshot->zones($context->tenant, $filter, $request, $now), $permits);
    }

    /**
     * {@inheritDoc}
     */
    public function zone(DnsCommandContext $context, ZoneSnapshotId $zone): ZoneSnapshotView
    {
        $this->guard->authorize($context, DnsPermission::View);
        $view = $this->snapshot->zone($context->tenant, $zone) ?? throw new DnsNotFoundException();
        if (!$this->guard->permits($context, DnsPermission::View, new DnsSubjectRef($view->connection, $view->providerZoneId))) {
            // A zone (or its connection) the person may not view answers like a hidden connection: not found (ZGB-I2).
            throw new DnsNotFoundException();
        }

        return $view;
    }

    /**
     * {@inheritDoc}
     */
    public function records(DnsCommandContext $context, ZoneSnapshotId $zone, RecordFilter $filter = new RecordFilter(), PageRequest $page = new PageRequest()): SnapshotPage
    {
        $view = $this->zone($context, $zone);
        // RECORD_ACCESS_CHECK per row (at most PageRequest::MAX_PER_PAGE checks, SEARCH_SCAN with a narrowing filter).
        $permits  = fn (RecordSnapshotView $record): bool => $this->guard->permits($context, DnsPermission::View, new DnsSubjectRef($view->connection, $view->providerZoneId, $record->providerRecordId));
        $narrowed = $filter->search !== '' || $filter->type instanceof RecordType;

        return $this->filtered($narrowed && !$context->system, $page, fn (PageRequest $request): SnapshotPage => $this->snapshot->records($context->tenant, $zone, $filter, $request), $permits);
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
     * One page of rows the context may view. Unfiltered: the store's page, its denied rows left out, the store's
     * total. With a narrowing filter (`$exact`): the matches are read in pages of {@see PageRequest::MAX_PER_PAGE} and
     * checked until the requested page plus one more permitted row is found, every match was read, or
     * {@see self::SEARCH_SCAN} matches were read (ZGE-M1). The total is exact only when every match was read without
     * filling the page plus one; otherwise it is a lower bound telling only whether a next page exists (ZGE-L1,
     * ZGH-L1/L2), and `truncated` marks a list cut at the cap.
     *
     * @template T of ZoneSnapshotView|RecordSnapshotView
     *
     * @param callable(PageRequest): SnapshotPage<T> $read
     * @param callable(T): bool $permits
     *
     * @return SnapshotPage<T>
     */
    private function filtered(bool $exact, PageRequest $page, callable $read, callable $permits): SnapshotPage
    {
        if (!$exact) {
            $found = $read($page);

            return new SnapshotPage(array_values(array_filter($found->items, $permits)), $found->total, $page);
        }
        $need      = $page->offset() + $page->perPage + 1;
        $permitted = [];
        $scanned   = 0;
        do {
            $found = $read(new PageRequest(intdiv($scanned, PageRequest::MAX_PER_PAGE) + 1, PageRequest::MAX_PER_PAGE));
            foreach ($found->items as $item) {
                if ($permits($item)) {
                    $permitted[] = $item;
                }
            }
            $scanned += PageRequest::MAX_PER_PAGE;
            $complete = $scanned >= $found->total;
        } while (!$complete && count($permitted) < $need && $scanned < self::SEARCH_SCAN);
        $items = array_slice($permitted, $page->offset(), $page->perPage);
        $more  = count($permitted) >= $need;
        if (!$more && $complete) {
            // Read to the end without filling the page: the exact number of permitted rows (ZGH-L2).
            return new SnapshotPage($items, count($permitted), $page);
        }

        // A lower bound made only of the request and the returned page (ZGH-L1, ZGI): never the number of permitted
        // rows in the scan window, so a page cut at the cap never tells how many of its matches are hidden; "more"
        // only says another permitted row was found.
        return new SnapshotPage($items, $page->offset() + count($items) + ($more ? 1 : 0), $page, false, !$more);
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
