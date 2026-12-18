<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Application;

use DateTimeImmutable;
use Nowo\DnsKitBundle\Domain\Dto\SnapshotWarning;
use Nowo\DnsKitBundle\Domain\Enum\RefreshPhase;
use Nowo\DnsKitBundle\Domain\Value\ConnectionId;
use Nowo\DnsKitBundle\Domain\Value\TenantRef;

/**
 * The working state of one refresh run (lease holder, generation, fetch start, pacer, counters). Created per run and
 * dropped with it: no service keeps it (worker mode).
 *
 * @internal
 */
final class RefreshRun
{
    /** Records stored by the run. */
    public int $records = 0;

    /** Rows the run added. */
    public int $added = 0;

    /** Rows the run changed. */
    public int $changed = 0;

    /** Rows the run removed (records deleted, zones tombstoned). */
    public int $removed = 0;

    /** Where the run is (the phase a failure reports). */
    public RefreshPhase $phase = RefreshPhase::Token;

    /** @var list<SnapshotWarning> what the run left out without failing (0.3.1) */
    public array $warnings = [];

    /** Calls booked at the last lease extension. */
    public int $extendedAt = 0;

    /**
     * Starts the run.
     */
    public function __construct(
        public readonly TenantRef $tenant,
        public readonly ConnectionId $connection,
        public readonly string $holder,
        public readonly int $generation,
        public readonly DateTimeImmutable $fetchStartedAt,
        public readonly RefreshPacer $pacer,
    ) {
    }
}
