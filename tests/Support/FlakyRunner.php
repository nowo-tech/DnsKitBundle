<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Tests\Support;

use Nowo\DnsKitBundle\Domain\Port\DnsWriteRunnerInterface;
use Nowo\TransactionContract\ConcurrencyConflict;
use Nowo\TransactionContract\TransientFailureKind;
use RuntimeException;

use function array_values;
use function in_array;

/**
 * A write runner that can make chosen units meet a lock conflict (`ConcurrencyConflict` after every attempt), to test
 * the bookkeeping paths without a second connection. `$failOn` lists the 1-based numbers of the next write calls that
 * fail, counted from the last {@see self::failNext()}.
 */
final class FlakyRunner implements DnsWriteRunnerInterface
{
    /** @var list<int> */
    private array $failOn = [];

    private int $calls = 0;

    /** @var (callable(): void)|null run once before the next write call (then cleared), to interleave another worker */
    public $beforeNextWrite;

    public function __construct(private readonly DnsWriteRunnerInterface $inner)
    {
    }

    /**
     * Makes the given upcoming write calls (1 = the next one) fail.
     */
    public function failNext(int ...$calls): void
    {
        $this->failOn = $calls === [] ? [1] : array_values($calls);
        $this->calls  = 0;
    }

    public function write(callable $work): mixed
    {
        if ($this->beforeNextWrite !== null) {
            $hook                  = $this->beforeNextWrite;
            $this->beforeNextWrite = null;
            $hook();
        }
        ++$this->calls;
        if (in_array($this->calls, $this->failOn, true)) {
            throw new ConcurrencyConflict(3, TransientFailureKind::Deadlock, 1, new RuntimeException('deadlock'));
        }

        return $this->inner->write($work);
    }

    public function inTransaction(): bool
    {
        return $this->inner->inTransaction();
    }
}
