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
     */
    public function __construct(public array $items, public ?string $nextCursor)
    {
    }
}
