<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Application;

use Nowo\DnsKitBundle\Domain\Dto\DnsCommandContext;
use Nowo\DnsKitBundle\Domain\Dto\PageRequest;
use Nowo\DnsKitBundle\Domain\Dto\RecordFilter;
use Nowo\DnsKitBundle\Domain\Dto\RecordSnapshotView;
use Nowo\DnsKitBundle\Domain\Dto\RefreshStateView;
use Nowo\DnsKitBundle\Domain\Dto\SnapshotPage;
use Nowo\DnsKitBundle\Domain\Dto\ZoneFilter;
use Nowo\DnsKitBundle\Domain\Dto\ZoneSnapshotView;
use Nowo\DnsKitBundle\Domain\Exception\DnsAccessDeniedException;
use Nowo\DnsKitBundle\Domain\Exception\DnsNotFoundException;
use Nowo\DnsKitBundle\Domain\Value\ZoneSnapshotId;

/**
 * Reads the stored snapshot (0.2.0, contract section 8): pages show zones and records without calling the provider.
 * Every method needs `View` (deny by default) and reads the context's tenant only; a foreign id is "not found"
 * (`DNS_002`), never "forbidden", and so is a zone the context may not view (0.2.1). Lists are filtered per object:
 * connections, zones and records the context may not view are left out; an unfiltered list still counts a hidden zone
 * or record in its total, a filtered one (search, status, expiry, record type) counts only permitted rows, as a lower
 * bound when it was not read to its end ({@see SnapshotPage::$exactTotal}, {@see SnapshotPage::$truncated}). A DDD
 * host reads the snapshot through this port instead of the mapped entities.
 */
interface DnsSnapshotReaderInterface
{
    /**
     * A page of the tenant's zones.
     *
     * @throws DnsAccessDeniedException
     *
     * @return SnapshotPage<ZoneSnapshotView>
     */
    public function zones(DnsCommandContext $context, ZoneFilter $filter = new ZoneFilter(), PageRequest $page = new PageRequest()): SnapshotPage;

    /**
     * One of the tenant's zones (tombstones included).
     *
     * @throws DnsAccessDeniedException the tenant gate or `View` itself refused
     * @throws DnsNotFoundException unknown, foreign, or a zone the context may not view
     */
    public function zone(DnsCommandContext $context, ZoneSnapshotId $zone): ZoneSnapshotView;

    /**
     * A page of one of the tenant's zones' records.
     *
     * @throws DnsAccessDeniedException
     * @throws DnsNotFoundException
     *
     * @return SnapshotPage<RecordSnapshotView>
     */
    public function records(DnsCommandContext $context, ZoneSnapshotId $zone, RecordFilter $filter = new RecordFilter(), PageRequest $page = new PageRequest()): SnapshotPage;

    /**
     * The refresh state of each of the tenant's connections, keyed by connection id (a connection never refreshed
     * has none).
     *
     * @throws DnsAccessDeniedException
     *
     * @return array<string, RefreshStateView>
     */
    public function connectionStates(DnsCommandContext $context): array;
}
