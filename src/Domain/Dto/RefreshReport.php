<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Dto;

use Nowo\DnsKitBundle\Domain\Enum\RefreshOutcome;
use Nowo\DnsKitBundle\Domain\Value\ConnectionId;

/**
 * The result of one refresh call (console output, Messenger handler, tests): the outcome, why it was skipped or the
 * error code of a failure, and the counts of a run.
 */
final readonly class RefreshReport
{
    /** Skipped: another run holds the lease. */
    public const SKIP_RUNNING = 'running';

    /** Skipped: the tenant gate is off. */
    public const SKIP_GATE = 'gate';

    /** Skipped: the connection is missing, being removed or needs a new token. */
    public const SKIP_CONNECTION = 'connection';

    /**
     * Holds the report.
     *
     * @param list<SnapshotWarning> $warnings what a good run left out without failing (0.3.1), merged over its zones
     */
    public function __construct(
        public ConnectionId $connection,
        public RefreshOutcome $outcome,
        public ?string $skipReason = null,
        public ?string $errorCode = null,
        public int $zoneCount = 0,
        public int $recordCount = 0,
        public int $added = 0,
        public int $changed = 0,
        public int $removed = 0,
        public int $durationMs = 0,
        public array $warnings = [],
    ) {
    }

    /**
     * A skipped call.
     */
    public static function skipped(ConnectionId $connection, string $reason): self
    {
        return new self($connection, RefreshOutcome::Skipped, $reason);
    }
}
