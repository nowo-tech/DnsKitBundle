<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Application;

use LogicException;
use Nowo\DnsKitBundle\Domain\Dto\DnsAuditEntry;
use Nowo\DnsKitBundle\Domain\Dto\DnsCommandContext;
use Nowo\DnsKitBundle\Domain\Enum\ConnectionStatus;
use Nowo\DnsKitBundle\Domain\Enum\DnsAction;
use Nowo\DnsKitBundle\Domain\Enum\DnsScope;
use Nowo\DnsKitBundle\Domain\Enum\RecordType;
use Nowo\DnsKitBundle\Domain\Enum\WriteOutcome;
use Nowo\DnsKitBundle\Domain\Event\DnsEvent;
use Nowo\DnsKitBundle\Domain\Exception\DnsAuthenticationException;
use Nowo\DnsKitBundle\Domain\Exception\DnsKitException;
use Nowo\DnsKitBundle\Domain\Exception\DnsScopeMissingException;
use Nowo\DnsKitBundle\Domain\Exception\DnsValidationException;
use Nowo\DnsKitBundle\Domain\Exception\DnsWriteInProgressException;
use Nowo\DnsKitBundle\Domain\Exception\ExceptionClass;
use Nowo\DnsKitBundle\Domain\Model\ConnectionRecord;
use Nowo\DnsKitBundle\Domain\Model\WriteLogEntry;
use Nowo\DnsKitBundle\Domain\Port\DnsAuditSinkInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsConnectionStoreInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsEventPublisherInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsIdGeneratorInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsKitSettingsProviderInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsWriteLogInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsWriteRunnerInterface;
use Nowo\DnsKitBundle\Domain\Settings\DnsKitSettings;
use Nowo\DnsKitBundle\Domain\Value\IdempotencyKey;
use Nowo\DnsKitBundle\Domain\Value\ProviderRecordId;
use Nowo\DnsKitBundle\Domain\Value\ProviderZoneId;
use Nowo\TransactionContract\ConcurrencyConflict;
use Nowo\TransactionContract\TransientFailureKind;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

use function hash;
use function json_encode;
use function max;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * The bookkeeping around one provider write (contract sections 10 and 11): the provider call itself always runs
 * **outside** any transaction (REQ-RUNTIME-003 rule 9; a call inside an open transaction is refused), and the bundle's
 * short units only touch the write log and the connection row.
 *
 * 1. {@see self::begin()}: with an idempotency key, reserve it (unit; a repeat returns the stored outcome without a
 *    provider call, a running one answers `DNS_015`, another request with the same key `DNS_001`; a reservation is
 *    taken over only after {@see self::staleSeconds()}, longer than any write the settings allow).
 * 2. The caller calls the provider.
 * 3. {@see self::fail()} or {@see self::succeed()}: one unit that locks the connection row (per-connection lock) and
 *    writes the outcome. A lock conflict after the provider succeeded answers `CONFLICT_002` (the provider already
 *    changed) while the event is still sent with `snapshotSynced: false`.
 * 4. {@see self::publish()}: the event, then the audit entry, after the unit.
 *
 * Stateless (worker mode): everything lives in the call's ticket.
 */
final readonly class DnsWriteExecutor
{
    /** Shortest time a pending reservation is kept before another request may take it over. */
    public const MIN_PENDING_STALE_SECONDS = 300;

    /** Most provider calls one write makes (lookup, write, idempotent re-lookup or emptiness check). */
    public const MAX_CALLS_PER_WRITE = 3;

    /** Margin added to the longest possible write, seconds. */
    public const STALE_MARGIN_SECONDS = 60;

    /**
     * Wires the ports.
     */
    public function __construct(
        private DnsWriteRunnerInterface $runner,
        private DnsWriteLogInterface $log,
        private DnsConnectionStoreInterface $connections,
        private DnsEventPublisherInterface $events,
        private DnsAuditSinkInterface $audit,
        private DnsKitSettingsProviderInterface $settings,
        private DnsIdGeneratorInterface $ids,
        private ClockInterface $clock,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * Refuses to run while a transaction is open on the bundle's connection: a provider call there would break rule 9,
     * and an event published there would precede the host's commit (D8, ZFN-L4).
     *
     * @throws LogicException
     */
    public function assertNoTransaction(): void
    {
        if ($this->runner->inTransaction()) {
            throw new LogicException('The DNS kit does not run inside an open database transaction (REQ-RUNTIME-003 rule 9; events follow its own commit): call it outside #[AsWriteUnit] and transactions.');
        }
    }

    /**
     * Opens the bookkeeping of a write: the write-log entry, reserved under the context's idempotency key.
     *
     * @throws DnsValidationException `idempotency_key_reused` when the key belongs to another request
     * @throws DnsWriteInProgressException when the key's call is still running
     * @throws DnsKitException the stored failure of an earlier call with the key
     * @throws ConcurrencyConflict
     */
    public function begin(DnsCommandContext $context, ConnectionRecord $connection, DnsAction $action, ?RecordType $type, ?ProviderZoneId $zone, ?ProviderRecordId $record, string $requestHash): WriteTicket
    {
        $this->assertNoTransaction();
        $now   = $this->clock->now();
        $key   = $context->idempotencyKey;
        $entry = new WriteLogEntry($this->ids->next(), $context->tenant, $connection->id, $action, $zone, $record, $type, $key, $key instanceof IdempotencyKey ? $requestHash : null, WriteOutcome::Pending, null, null, $context->actor, $now);
        if (!$key instanceof IdempotencyKey) {
            return new WriteTicket($entry, false);
        }

        $stale    = $now->modify('-' . self::staleSeconds($this->settings->settings()) . ' seconds');
        $existing = $this->runner->write(fn (): ?WriteLogEntry => $this->log->reserve($entry, $stale));
        if ($existing === null) {
            return new WriteTicket($entry, true);
        }
        if ($existing->requestHash !== $requestHash) {
            throw new DnsValidationException('idempotency_key_reused');
        }

        return match ($existing->outcome) {
            WriteOutcome::Done    => new WriteTicket($entry, false, $existing),
            WriteOutcome::Failed  => throw DnsKitException::fromCode($existing->errorCode ?? ''),
            WriteOutcome::Pending => throw new DnsWriteInProgressException(),
        };
    }

    /**
     * Records a failed provider call (best effort: a lock conflict here is logged, the caller rethrows the provider
     * failure). A transient failure frees the idempotency key; a 401 marks the connection invalid; a 403 flips the
     * scope to Missing (Q-DNS-7).
     */
    public function fail(WriteTicket $ticket, DnsKitException $failure, ?RecordType $type = null): void
    {
        $entry = $ticket->entry;
        $now   = $this->clock->now();

        try {
            // @igor-ignore - the runner calls the closure once per attempt and keeps nothing; the write log is a DBAL store.
            $this->runner->write(function () use ($ticket, $entry, $failure, $now, $type): void {
                if ($failure instanceof DnsScopeMissingException && $failure->scope instanceof DnsScope) {
                    $this->connections->markScopeMissing($entry->tenant, $entry->connection, $failure->scope, $now);
                }
                if ($failure instanceof DnsAuthenticationException) {
                    $this->connections->markInvalid($entry->tenant, $entry->connection, $now);
                }
                $failed = $entry->finished(WriteOutcome::Failed, null, null, $failure->errorCode(), null, $now, $type);
                if (!$ticket->reserved) {
                    // @igor-ignore - a database insert, not a change of the service.
                    $this->log->append($failed);
                } elseif (!($failure->isTransient() ? $this->log->release($entry) : $this->log->finish($failed))) {
                    $this->logger?->warning('DNS kit write reservation was taken over by another request.', ['action' => $entry->action->value]);
                }
            });
        } catch (ConcurrencyConflict) {
            $this->logger?->warning('DNS kit could not record a failed provider write (lock conflict).', ['action' => $entry->action->value, 'error_code' => $failure->errorCode()]);
        }
    }

    /**
     * Records a successful provider call under the per-connection lock, together with the snapshot change of the write
     * (0.2.0: `$snapshot` runs in the same unit, after the lock). Returns the `CONFLICT_002` conflict to throw once the
     * event is published when the unit could not commit (the provider already changed), else null.
     *
     * @param (callable(): void)|null $snapshot
     *
     * @throws ConcurrencyConflict `committed: true` when the reservation was taken over by another request (ZFN-L1):
     *                             that request reports the write, so the caller publishes nothing
     */
    public function succeed(WriteTicket $ticket, ?ProviderZoneId $zone, ?ProviderRecordId $record, ?string $flag, ?RecordType $type = null, ?callable $snapshot = null): ?ConcurrencyConflict
    {
        $entry = $ticket->entry;
        $done  = $entry->finished(WriteOutcome::Done, $zone, $record, null, $flag, $this->clock->now(), $type);

        try {
            // @igor-ignore - the runner calls the closure once per attempt and keeps nothing; the write log is a DBAL store.
            $kept = $this->runner->write(function () use ($ticket, $entry, $done, $snapshot): bool {
                $status = $this->connections->lock($entry->tenant, $entry->connection);
                if ($snapshot !== null && $status instanceof ConnectionStatus && $status !== ConnectionStatus::Removing) {
                    // A connection removed meanwhile gets no snapshot row back (ZFY-F9).
                    $snapshot();
                }
                if ($ticket->reserved) {
                    return $this->log->finish($done);
                }
                // @igor-ignore - a database insert, not a change of the service.
                $this->log->append($done);

                return true;
            });
        } catch (ConcurrencyConflict $conflict) {
            $this->logger?->warning('DNS kit provider write succeeded but its bookkeeping met a lock conflict (CONFLICT_002).', ['action' => $entry->action->value, 'attempts' => $conflict->attempts]);

            return new ConcurrencyConflict($conflict->attempts, $conflict->kind, null, $conflict, true);
        }
        if (!$kept) {
            // ZFN-L1: another request took the reservation over and reports this write; no event, no audit entry here.
            $this->logger?->warning('DNS kit write reservation was taken over by another request (CONFLICT_002).', ['action' => $entry->action->value]);

            throw new ConcurrencyConflict(1, TransientFailureKind::Retryable, null, new RuntimeException('The idempotency reservation was taken over by another request.'), true);
        }

        return null;
    }

    /**
     * How long a pending reservation is kept before another request may take it over (ZFN-L1): at least the longest
     * write the settings allow (`MAX_CALLS_PER_WRITE` calls, each with every retry at `max_duration` and every wait at
     * `max_backoff_seconds`) plus a margin, and never less than {@see self::MIN_PENDING_STALE_SECONDS}.
     */
    public static function staleSeconds(DnsKitSettings $settings): int
    {
        $call = ($settings->retries + 1) * $settings->maxDuration + $settings->retries * $settings->maxBackoffSeconds;

        return max(self::MIN_PENDING_STALE_SECONDS, self::MAX_CALLS_PER_WRITE * $call + self::STALE_MARGIN_SECONDS);
    }

    /**
     * Publishes an event and records its audit entry (after the unit). An audit failure is logged, or rethrown with
     * `audit.fail_mode: strict`.
     *
     * @throws Throwable the audit failure in strict mode
     */
    public function publish(DnsEvent $event): void
    {
        $this->events->publish($event);

        try {
            $this->audit->record(DnsAuditEntry::of($event));
        } catch (Throwable $e) {
            if ($this->settings->settings()->auditFailMode === DnsKitSettings::AUDIT_STRICT) {
                throw $e;
            }
            $this->logger?->error('DNS kit audit entry failed after a write.', ['key' => $event->auditKey(), 'exception_class' => ExceptionClass::of($e)]);
        }
    }

    /**
     * The failure with the scope the call needed, when the provider refused it for a missing permission.
     */
    public static function scoped(DnsKitException $failure, DnsScope $scope): DnsKitException
    {
        return $failure instanceof DnsScopeMissingException && !$failure->scope instanceof DnsScope ? $failure->withScope($scope) : $failure;
    }

    /**
     * The request hash of an idempotent write: SHA-256 of the canonical JSON of its parts.
     *
     * @param list<scalar|null> $parts
     */
    public static function requestHash(array $parts): string
    {
        return hash('sha256', json_encode($parts, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}
