<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Tests\Support;

use Nowo\DnsKitBundle\Domain\Port\DnsWriteRunnerInterface;

/**
 * A write runner without a database: runs the work once (unit tests of the services with stubbed stores).
 */
final class ImmediateRunner implements DnsWriteRunnerInterface
{
    public function write(callable $work): mixed
    {
        return $work(1);
    }

    public function inTransaction(): bool
    {
        return false;
    }
}
