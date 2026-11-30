<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Infrastructure\Cloudflare;

use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\NativeClock;

use const PHP_SAPI;

/**
 * Whether the current run may wait before a retry, and the wait itself (contract section 14 rule 5): only the console
 * and Messenger consumers (the `cli` SAPI) wait; a web request never sleeps and gets the rate-limit failure at once.
 * Decided on every call (never at container build: a worker container is built in the CLI and serves the web). The
 * wait goes through the Symfony clock, so tests use a mock clock that does not sleep.
 */
final readonly class Backoff
{
    /**
     * @param bool|null $canWait forces the answer (`outbound.backoff: always | never`, tests); null (`auto`) reads the
     *                           SAPI on each call: only `cli` waits. A host that serves HTTP from the `cli` SAPI
     *                           (RoadRunner, Swoole, ReactPHP) must set `never` (ZFN-I2)
     */
    public function __construct(private ?bool $canWait = null, private ClockInterface $clock = new NativeClock())
    {
    }

    /**
     * Whether this run may wait.
     */
    public function canWait(): bool
    {
        return $this->canWait ?? PHP_SAPI === 'cli';
    }

    /**
     * Waits the given seconds (console and Messenger only: {@see self::canWait()} is checked by the caller).
     */
    public function wait(int $seconds): void
    {
        $this->clock->sleep($seconds);
    }
}
