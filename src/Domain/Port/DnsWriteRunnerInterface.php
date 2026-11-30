<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Port;

use Nowo\TransactionContract\ConcurrencyConflict;

/**
 * Runs one short write unit: one transaction on the bundle's connection, replayed after a lock conflict (contract
 * section 10). The work must not call a provider, send mail or touch files (REQ-RUNTIME-003 rule 9).
 */
interface DnsWriteRunnerInterface
{
    /**
     * Runs the work in a unit; the work receives the attempt number (1-based) and keeps no state between attempts.
     *
     * @template T
     *
     * @param callable(int): T $work
     *
     * @throws ConcurrencyConflict when every attempt met a lock conflict
     *
     * @return T
     */
    public function write(callable $work): mixed;

    /**
     * Whether a transaction is open on the bundle's connection (a provider call is then refused, rule 9).
     */
    public function inTransaction(): bool;
}
