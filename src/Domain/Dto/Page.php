<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Dto;

/**
 * One page of a provider listing; `nextCursor` is opaque (pass it back as is) and null on the last page.
 *
 * @template T of Zone|DnsRecord
 */
final readonly class Page
{
    /**
     * @param list<T> $items
     * @param int|null $total how many rows the provider holds for the listing, of every type (records of types the
     *                        kit does not manage included), when it says so
     * @param list<SnapshotWarning> $warnings what the page left out without failing (0.3.1: skipped record types,
     *                                        malformed objects)
     */
    public function __construct(public array $items, public ?string $nextCursor, public ?int $total = null, public array $warnings = [])
    {
    }
}
