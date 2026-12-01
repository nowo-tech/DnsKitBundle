<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Dto;

use DateTimeImmutable;
use Nowo\DnsKitBundle\Domain\Enum\RefreshStatus;
use Nowo\DnsKitBundle\Domain\Value\ConnectionId;

/**
 * The refresh state of one connection (table `<prefix>dns_refresh_state`): status, the last attempt, success and
 * failure (code, time and detail: phase, HTTP status, provider numeric codes; never a body), the pending request and
 * the counts of the last good run. No lease holder is exposed.
 */
final readonly class RefreshStateView
{
    /**
     * @param array<string, int|list<int>|string|null> $lastErrorDetail
     */
    public function __construct(
        public ConnectionId $connection,
        public RefreshStatus $status,
        public int $generation,
        public ?DateTimeImmutable $leaseUntil,
        public ?DateTimeImmutable $lastAttemptAt,
        public ?DateTimeImmutable $lastSuccessAt,
        public ?string $lastErrorCode,
        public ?DateTimeImmutable $lastErrorAt,
        public array $lastErrorDetail,
        public ?DateTimeImmutable $requestedAt,
        public int $zoneCount,
        public int $recordCount,
        public int $version,
    ) {
    }

    /**
     * Whether a run holds an unexpired lease at `$now`.
     */
    public function isRunning(DateTimeImmutable $now): bool
    {
        return $this->status === RefreshStatus::Running && $this->leaseUntil instanceof DateTimeImmutable && $this->leaseUntil > $now;
    }

    /**
     * Whether the snapshot is older than the given hours at `$now` (never refreshed counts as stale).
     */
    public function isStale(int $hours, DateTimeImmutable $now): bool
    {
        return !$this->lastSuccessAt instanceof DateTimeImmutable || $this->lastSuccessAt < $now->modify('-' . $hours . ' hours');
    }
}
