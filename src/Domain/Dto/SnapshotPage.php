<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Dto;

use function intdiv;

/**
 * One page of a snapshot listing with the total number of matching rows.
 *
 * When `exactTotal` is false (0.2.1: a person's narrowed list that was not read to its end), `total` is a lower bound
 * that only says whether a next page exists (`hasMore()`), never how many rows match; `truncated` then says the
 * reader stopped at its scan cap and the person should refine the filter.
 *
 * @template T of ZoneSnapshotView|RecordSnapshotView
 */
final readonly class SnapshotPage
{
    /**
     * @param list<T> $items
     * @param bool $exactTotal whether `total` is the exact number of rows the list holds
     * @param bool $truncated whether the reader stopped at its scan cap before reaching the requested rows' end
     */
    public function __construct(public array $items, public int $total, public PageRequest $request, public bool $exactTotal = true, public bool $truncated = false)
    {
    }

    /**
     * Whether a page follows this one.
     */
    public function hasMore(): bool
    {
        return $this->request->page < $this->pages();
    }

    /**
     * The number of pages (at least 1).
     */
    public function pages(): int
    {
        return $this->total === 0 ? 1 : intdiv($this->total - 1, $this->request->perPage) + 1;
    }
}
