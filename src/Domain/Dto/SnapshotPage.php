<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Dto;

use function intdiv;

/**
 * One page of a snapshot listing with the total number of matching rows.
 *
 * @template T of ZoneSnapshotView|RecordSnapshotView
 */
final readonly class SnapshotPage
{
    /**
     * @param list<T> $items
     */
    public function __construct(public array $items, public int $total, public PageRequest $request)
    {
    }

    /**
     * The number of pages (at least 1).
     */
    public function pages(): int
    {
        return $this->total === 0 ? 1 : intdiv($this->total - 1, $this->request->perPage) + 1;
    }
}
