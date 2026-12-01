<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Tests\Support;

use Nowo\DnsKitBundle\Domain\Port\DnsSleeperInterface;
use Symfony\Component\Clock\MockClock;

use function count;

/**
 * A sleeper that advances the mock clock and records the waits.
 */
final class RecordingSleeper implements DnsSleeperInterface
{
    /** @var list<float> */
    public array $waits = [];

    /** @var (callable(int): void)|null called with the wait number before each wait (1-based) */
    public $onSleep;

    public function __construct(private readonly MockClock $clock)
    {
    }

    public function sleep(float $seconds): void
    {
        $this->waits[] = $seconds;
        if ($this->onSleep !== null) {
            ($this->onSleep)(count($this->waits));
        }
        $this->clock->sleep($seconds);
    }
}
