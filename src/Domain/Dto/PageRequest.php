<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Dto;

use Nowo\DnsKitBundle\Domain\Exception\DnsValidationException;

/**
 * One page of a snapshot listing: the 1-based page number and the page size (1 to {@see self::MAX_PER_PAGE}).
 */
final readonly class PageRequest
{
    /** Largest page size. */
    public const MAX_PER_PAGE = 200;

    /** Highest page number (keeps offsets bounded). */
    public const MAX_PAGE = 10000;

    /**
     * @throws DnsValidationException `page_invalid`
     */
    public function __construct(public int $page = 1, public int $perPage = 50)
    {
        if ($page < 1 || $page > self::MAX_PAGE || $perPage < 1 || $perPage > self::MAX_PER_PAGE) {
            throw new DnsValidationException('page_invalid');
        }
    }

    /**
     * The row offset of the page.
     */
    public function offset(): int
    {
        return ($this->page - 1) * $this->perPage;
    }
}
