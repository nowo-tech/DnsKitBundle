<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Dto;

use Nowo\DnsKitBundle\Domain\Enum\RecordType;
use Nowo\DnsKitBundle\Domain\Exception\DnsValidationException;

use function mb_strlen;
use function preg_match;
use function trim;

/**
 * The filters of a zone's record list (contract section 16): one record type and a search in the name or content.
 */
final readonly class RecordFilter
{
    /** The search text, trimmed (empty = no search). */
    public string $search;

    /**
     * @throws DnsValidationException `search_invalid`
     */
    public function __construct(public ?RecordType $type = null, string $search = '')
    {
        $search = trim($search);
        if (mb_strlen($search, 'UTF-8') > ZoneFilter::MAX_SEARCH || preg_match('/\A[^\p{Cc}]*\z/u', $search) !== 1) {
            throw new DnsValidationException('search_invalid');
        }
        $this->search = $search;
    }
}
