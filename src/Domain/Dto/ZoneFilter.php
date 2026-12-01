<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Dto;

use Nowo\DnsKitBundle\Domain\Enum\ZoneStatus;
use Nowo\DnsKitBundle\Domain\Exception\DnsValidationException;
use Nowo\DnsKitBundle\Domain\Value\ConnectionId;

use function mb_strlen;
use function preg_match;
use function trim;

/**
 * The filters of the zone list (contract section 16): one connection, one status, a search in the zone name, zones
 * whose registrar expiry falls within N days, and whether tombstones (deleted zones) are listed.
 */
final readonly class ZoneFilter
{
    /** Longest search text in characters. */
    public const MAX_SEARCH = 100;

    /** The search text, trimmed (empty = no search). */
    public string $search;

    /**
     * @param list<ConnectionId>|null $visibleConnections the connections the reader may show (set by the reader from
     *                                                    the per-connection `View` checks; null = every one)
     *
     * @throws DnsValidationException `search_invalid` or `expiring_invalid`
     */
    public function __construct(
        public ?ConnectionId $connection = null,
        public ?ZoneStatus $status = null,
        string $search = '',
        public ?int $expiringWithinDays = null,
        public bool $includeDeleted = false,
        public ?array $visibleConnections = null,
    ) {
        $search = trim($search);
        if (mb_strlen($search, 'UTF-8') > self::MAX_SEARCH || preg_match('/\A[^\p{Cc}]*\z/u', $search) !== 1) {
            throw new DnsValidationException('search_invalid');
        }
        if ($expiringWithinDays !== null && ($expiringWithinDays < 0 || $expiringWithinDays > 3650)) {
            throw new DnsValidationException('expiring_invalid');
        }
        $this->search = $search;
    }

    /**
     * The same filter limited to the given connections.
     *
     * @param list<ConnectionId> $connections
     */
    public function onlyConnections(array $connections): self
    {
        return new self($this->connection, $this->status, $this->search, $this->expiringWithinDays, $this->includeDeleted, $connections);
    }
}
