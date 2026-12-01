<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Application;

use DateTimeImmutable;
use Nowo\DnsKitBundle\Domain\Port\DnsSleeperInterface;
use Psr\Clock\ClockInterface;

use function max;

/**
 * The pacing of one refresh run (contract section 14 rule 6): at most `outbound.max_requests_per_second` provider
 * calls per second for the run's connection, as a token bucket kept in this object only (one per run, never shared,
 * never kept by a service: worker mode). The provider's 429 stays the authority across workers (risk R3).
 *
 * @internal
 */
final class RefreshPacer
{
    /** When the next call may start. */
    private ?DateTimeImmutable $nextAt = null;

    /** Calls made by the run. */
    private int $calls = 0;

    /**
     * @param int $perSecond calls per second (at least 1)
     */
    public function __construct(private readonly int $perSecond, private readonly ClockInterface $clock, private readonly DnsSleeperInterface $sleeper)
    {
    }

    /**
     * Waits until `$cost` more calls may start, then books them.
     */
    public function take(int $cost = 1): void
    {
        $now = $this->clock->now();
        if ($this->nextAt instanceof DateTimeImmutable && $this->nextAt > $now) {
            $this->sleeper->sleep((float) $this->nextAt->format('U.u') - (float) $now->format('U.u'));
            $now = $this->clock->now();
        }
        $start  = $this->nextAt instanceof DateTimeImmutable && $this->nextAt > $now ? $this->nextAt : $now;
        $micros = (int) (1000000 * max(1, $cost) / max(1, $this->perSecond));
        // @igor-ignore - a per-run object built by the refresher for one run, never a container service.
        $this->nextAt = $start->modify('+' . $micros . ' microseconds');
        // @igor-ignore - a per-run object built by the refresher for one run, never a container service.
        $this->calls += max(1, $cost);
    }

    /**
     * How many calls the run booked.
     */
    public function calls(): int
    {
        return $this->calls;
    }
}
