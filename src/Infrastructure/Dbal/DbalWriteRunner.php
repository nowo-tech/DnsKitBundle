<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Infrastructure\Dbal;

use Doctrine\DBAL\Connection;
use Nowo\DnsKitBundle\Domain\Port\DnsWriteRunnerInterface;
use Nowo\TransactionContract\TransactionRunnerInterface;
use Nowo\TransactionDoctrine\WriteUnit\WriteUnitInterface;

/**
 * {@see DnsWriteRunnerInterface} on transaction-doctrine: a write unit (replay after a deadlock, lock-wait timeout or
 * serialization failure; `ConcurrencyConflict` after the last attempt, `committed: true` when an attempt had
 * committed) around one DBAL transaction on the bundle's connection (`DoctrineTransactionRunner::forConnection()`:
 * savepoint-aware nesting, leftover levels rolled back). No entity manager is touched ({@see ConnectionOnlyRegistry}).
 */
final readonly class DbalWriteRunner implements DnsWriteRunnerInterface
{
    /**
     * @param WriteUnitInterface $writeUnit the bundle's write unit
     * @param TransactionRunnerInterface $transactions `DoctrineTransactionRunner::forConnection()` on the same connection
     * @param Connection $connection the bundle's connection
     */
    public function __construct(private WriteUnitInterface $writeUnit, private TransactionRunnerInterface $transactions, private Connection $connection)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function write(callable $work): mixed
    {
        $attempt = 0;

        // @igor-ignore - the write unit runs the closure once per attempt and keeps nothing.
        return $this->writeUnit->run(function () use (&$attempt, $work): mixed {
            $current = ++$attempt;

            return $this->transactions->run(static fn (): mixed => $work($current));
        });
    }

    /**
     * {@inheritDoc}
     */
    public function inTransaction(): bool
    {
        return $this->connection->isTransactionActive();
    }
}
