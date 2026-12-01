<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Port;

/**
 * Waits between provider calls of a refresh run (pacing per connection, contract section 14 rule 6). Only console and
 * Messenger runs refresh, so only they ever wait; tests use a clock that does not sleep.
 */
interface DnsSleeperInterface
{
    /**
     * Waits the given seconds.
     */
    public function sleep(float $seconds): void;
}
