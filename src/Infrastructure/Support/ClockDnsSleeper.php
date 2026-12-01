<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Infrastructure\Support;

use Nowo\DnsKitBundle\Domain\Port\DnsSleeperInterface;
use Symfony\Component\Clock\ClockInterface;

use function max;

/**
 * {@see DnsSleeperInterface} on the Symfony clock (a mock clock in tests advances instead of sleeping).
 */
final readonly class ClockDnsSleeper implements DnsSleeperInterface
{
    /**
     * Wires the clock.
     */
    public function __construct(private ClockInterface $clock)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function sleep(float $seconds): void
    {
        $this->clock->sleep(max(0.0, $seconds));
    }
}
