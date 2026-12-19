<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Application;

use DateTimeImmutable;
use Nowo\DnsKitBundle\Domain\Dto\DnsCommandContext;
use Nowo\DnsKitBundle\Domain\Dto\DnsRecord;
use Nowo\DnsKitBundle\Domain\Dto\RefreshReport;
use Nowo\DnsKitBundle\Domain\Dto\RefreshStateView;
use Nowo\DnsKitBundle\Domain\Dto\SnapshotWarning;
use Nowo\DnsKitBundle\Domain\Dto\Zone;
use Nowo\DnsKitBundle\Domain\Dto\ZoneDetails;
use Nowo\DnsKitBundle\Domain\Dto\ZoneSnapshotView;
use Nowo\DnsKitBundle\Domain\Enum\ConnectionStatus;
use Nowo\DnsKitBundle\Domain\Enum\DnsPermission;
use Nowo\DnsKitBundle\Domain\Enum\RefreshOutcome;
use Nowo\DnsKitBundle\Domain\Enum\RefreshPhase;
use Nowo\DnsKitBundle\Domain\Enum\RefreshReason;
use Nowo\DnsKitBundle\Domain\Event\DnsSnapshotRefreshed;
use Nowo\DnsKitBundle\Domain\Event\DnsSnapshotRefreshFailed;
use Nowo\DnsKitBundle\Domain\Exception\DnsAccessDeniedException;
use Nowo\DnsKitBundle\Domain\Exception\DnsAuthenticationException;
use Nowo\DnsKitBundle\Domain\Exception\DnsKitException;
use Nowo\DnsKitBundle\Domain\Exception\DnsLimitExceededException;
use Nowo\DnsKitBundle\Domain\Exception\DnsNotFoundException;
use Nowo\DnsKitBundle\Domain\Exception\DnsProviderResponseException;
use Nowo\DnsKitBundle\Domain\Exception\DnsProviderUnavailableException;
use Nowo\DnsKitBundle\Domain\Exception\DnsValidationException;
use Nowo\DnsKitBundle\Domain\Exception\ExceptionClass;
use Nowo\DnsKitBundle\Domain\Model\ConnectionRecord;
use Nowo\DnsKitBundle\Domain\Port\DnsConnectionStoreInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsEventPublisherInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsIdGeneratorInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsKitSettingsProviderInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsProviderInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsRefreshQueueInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsSleeperInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsSnapshotStoreInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsWriteRunnerInterface;
use Nowo\DnsKitBundle\Domain\Settings\DnsKitSettings;
use Nowo\DnsKitBundle\Domain\Value\ConnectionId;
use Nowo\DnsKitBundle\Domain\Value\DnsApiToken;
use Nowo\DnsKitBundle\Domain\Value\DnsSubjectRef;
use Nowo\DnsKitBundle\Domain\Value\TenantRef;
use Nowo\TransactionContract\ConcurrencyConflict;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SensitiveParameter;
use Throwable;

use function array_chunk;
use function array_map;
use function count;
use function in_array;
use function max;

/**
 * {@see DnsSnapshotRefresherInterface} (contract sections 9 and 10). One run of one connection:
 *
 * 1. **Lease** (tiny unit): the connection row locked and still active (ZGB-L2), the state row's lease, a new
 *    generation, the pending request cleared; held ⇒ skipped.
 * 2. **Fetch** with no transaction and no lock, paced per connection ({@see RefreshPacer}): the zone list (capped by
 *    `limits.max_zones_per_connection`), then zone by zone the enrichments and the records (capped by
 *    `limits.max_records_per_zone`). The lease is extended every {@see self::EXTEND_EVERY} calls; a lost lease stops
 *    the run.
 * 3. **Apply** zone by zone right after its fetch, in short units (the zone, then records in batches of
 *    {@see self::CHUNK}), each unit first locking the connection row (still active) and checking that the run still
 *    holds the lease; a zone written locally after the fetch began is left alone (a refresh never reverts a newer
 *    write).
 * 4. **Sweep** a zone's unseen records once its records were fully fetched, and the connection's unseen zones
 *    (tombstones) once every zone was handled: a failed run never sweeps what it did not finish.
 * 5. **Finish** (status ok, counts) or **fail** (status failed, `DNS_0xx` code, time, detail; the snapshot keeps the
 *    last good data plus the chunks already applied; a 401 marks the connection invalid), then the event (and, for a
 *    failure, the audit entry). A request made while the run was going on is sent again at the end.
 *
 * What a listing skipped without failing (0.3.1: records of types the kit does not manage, objects it cannot read,
 * optional sections the token may not read) is kept with each zone ({@see ZoneSnapshotView::$warnings}), merged into
 * the report and the event, and logged with codes, types and counts only.
 *
 * Stateless (worker mode): each run builds its own pacer and counters; the token lives in a local variable.
 */
final readonly class DnsSnapshotRefresher implements DnsSnapshotRefresherInterface
{
    /** Rows per apply or sweep unit. */
    public const CHUNK = 500;

    /** Provider calls between two lease extensions. */
    public const EXTEND_EVERY = 50;

    /** Connections read per page of a scheduled run. */
    private const TARGET_PAGE = 100;

    /**
     * Wires the collaborators.
     */
    public function __construct(
        private DnsKitGuard $guard,
        private ProviderRegistry $providers,
        private ConnectionAccess $access,
        private DnsConnectionStoreInterface $connections,
        private DnsSnapshotStoreInterface $snapshot,
        private DnsWriteRunnerInterface $runner,
        private DnsWriteExecutor $writes,
        private DnsEventPublisherInterface $events,
        private DnsRefreshQueueInterface $queue,
        private DnsKitSettingsProviderInterface $settings,
        private DnsIdGeneratorInterface $ids,
        private DnsSleeperInterface $sleeper,
        private ClockInterface $clock,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function request(DnsCommandContext $context, ConnectionId $connection): bool
    {
        $this->guard->authorize($context, DnsPermission::View, new DnsSubjectRef($connection));
        $this->access->load($context, $connection);

        return $this->enqueue($context->tenant, $connection, RefreshReason::Manual);
    }

    /**
     * A write's follow-up refresh (contract section 9.1, debounced): best effort, never fails the write that asked
     * for it (the next scheduled run settles the snapshot anyway).
     */
    public function followUp(TenantRef $tenant, ConnectionId $connection): void
    {
        try {
            // A connection that is not active (removing or invalid) gets no request (ZFY-F9); the request unit checks
            // it again under the row lock (ZGB-L2).
            if ($this->connections->find($tenant, $connection)?->status !== ConnectionStatus::Active) {
                return;
            }
            $this->enqueue($tenant, $connection, RefreshReason::Write);
        } catch (Throwable $e) {
            $this->logger?->warning('DNS kit could not request the follow-up refresh of a write.', ['exception_class' => ExceptionClass::of($e)]);
        }
    }

    /**
     * {@inheritDoc}
     */
    public function refreshNow(DnsCommandContext $context, ConnectionId $connection, RefreshReason $reason = RefreshReason::Manual): RefreshReport
    {
        try {
            $this->guard->authorize($context, DnsPermission::View, new DnsSubjectRef($connection));
            $record = $this->access->load($context, $connection);
        } catch (DnsAccessDeniedException|DnsNotFoundException $e) {
            if (!$context->system) {
                throw $e;
            }

            return RefreshReport::skipped($connection, $e instanceof DnsAccessDeniedException ? RefreshReport::SKIP_GATE : RefreshReport::SKIP_CONNECTION);
        }
        if (!$record->isActive()) {
            return RefreshReport::skipped($connection, RefreshReport::SKIP_CONNECTION);
        }
        $this->writes->assertNoTransaction();

        return $this->run($context, $record, $reason);
    }

    /**
     * {@inheritDoc}
     */
    public function refreshTenant(DnsCommandContext $context): array
    {
        $this->guard->authorize($context, DnsPermission::View);
        $reports = [];
        foreach ($this->connections->listByTenant($context->tenant) as $record) {
            try {
                $reports[] = $this->refreshNow($context, $record->id, RefreshReason::Schedule);
            } catch (DnsAccessDeniedException|DnsNotFoundException $e) {
                // One refused or removed connection does not stop the others (ZFY-F10).
                $reports[] = RefreshReport::skipped($record->id, $e instanceof DnsAccessDeniedException ? RefreshReport::SKIP_GATE : RefreshReport::SKIP_CONNECTION);
            }
        }

        return $reports;
    }

    /**
     * Runs a refresh of every active connection of every tenant (the scheduled run, `nowo:dns-kit:refresh --all`),
     * or only of those with a pending request. Each tenant's gate is checked per connection; a gated tenant is
     * skipped.
     *
     * @return list<RefreshReport>
     */
    public function refreshAll(bool $requestedOnly = false): array
    {
        $reports = [];
        foreach ($this->targets($requestedOnly) as [$tenant, $connection]) {
            $reports[] = $this->refreshNow(DnsCommandContext::system($tenant), $connection, RefreshReason::Schedule);
        }

        return $reports;
    }

    /**
     * Sends one refresh request per active connection of every tenant (the Scheduler bridge fans the schedule out
     * into per-connection messages). Returns how many were sent.
     */
    public function enqueueAll(): int
    {
        $sent = 0;
        foreach ($this->targets(false) as [$tenant, $connection]) {
            $sent += $this->enqueue($tenant, $connection, RefreshReason::Schedule) ? 1 : 0;
        }

        return $sent;
    }

    /**
     * Every refresh target (keyset paging).
     *
     * @return iterable<array{0: TenantRef, 1: ConnectionId}>
     */
    private function targets(bool $requestedOnly): iterable
    {
        $after = null;
        do {
            $page = $this->snapshot->targets($requestedOnly, $after, self::TARGET_PAGE);
            foreach ($page as $target) {
                yield $target;
                $after = $target[1]->value;
            }
        } while (count($page) === self::TARGET_PAGE);
    }

    /**
     * Records a request and sends it unless a pending one covers it.
     *
     * @throws ConcurrencyConflict
     */
    private function enqueue(TenantRef $tenant, ConnectionId $connection, RefreshReason $reason): bool
    {
        $now      = $this->clock->now();
        $debounce = $now->modify('-' . $this->settings->settings()->debounceSeconds . ' seconds');
        // @igor-ignore - the runner calls the closure once per attempt and keeps nothing.
        $send = $this->runner->write(function () use ($tenant, $connection, $now, $debounce): bool {
            if (!$this->activeLocked($tenant, $connection)) {
                // Removed (or no longer active) meanwhile: no state row comes back (ZGB-L2).
                return false;
            }
            $this->snapshot->ensureState($tenant, $connection);

            return $this->snapshot->request($tenant, $connection, $now, $debounce);
        });
        if ($send) {
            $this->queue->enqueue($tenant, $connection, $reason);
        }

        return $send;
    }

    /**
     * One run (lease taken here).
     */
    private function run(DnsCommandContext $context, ConnectionRecord $record, RefreshReason $reason): RefreshReport
    {
        $tenant   = $context->tenant;
        $id       = $record->id;
        $settings = $this->settings->settings();
        $holder   = $this->ids->next();
        $started  = $this->clock->now();
        $until    = $started->modify('+' . $settings->leaseSeconds . ' seconds');

        try {
            // @igor-ignore - the runner calls the closure once per attempt and keeps nothing.
            $generation = $this->runner->write(function () use ($tenant, $id, $holder, $started, $until): false|int|null {
                if (!$this->activeLocked($tenant, $id)) {
                    // Removed (or no longer active) since it was loaded: no state row comes back (ZGB-L2).
                    return false;
                }
                $this->snapshot->ensureState($tenant, $id);

                return $this->snapshot->lease($tenant, $id, $holder, $started, $until);
            });
        } catch (ConcurrencyConflict) {
            return RefreshReport::skipped($id, RefreshReport::SKIP_RUNNING);
        }
        if ($generation === false) {
            return RefreshReport::skipped($id, RefreshReport::SKIP_CONNECTION);
        }
        if ($generation === null) {
            return RefreshReport::skipped($id, RefreshReport::SKIP_RUNNING);
        }

        $run = new RefreshRun($tenant, $id, $holder, $generation, $started, new RefreshPacer($settings->maxRequestsPerSecond, $this->clock, $this->sleeper));
        $this->logger?->info('DNS kit refresh started.', ['connection' => $id->value, 'reason' => $reason->value]);

        try {
            $token      = $this->access->open($record);
            $provider   = $this->providers->get($record->provider);
            $run->phase = RefreshPhase::Zones;
            $zones      = $this->fetchZones($provider, $token, $run, $settings);
            foreach ($zones as $zone) {
                $this->refreshZone($provider, $token, $zone, $run, $settings);
            }
            $run->phase = RefreshPhase::Apply;
            $this->unit($run, function () use ($tenant, $id, $run): void {
                $run->removed += $this->snapshot->sweepZones($tenant, $id, $run->generation, $run->fetchStartedAt, $this->clock->now());
            });
            $finished = $this->runner->write(fn (): bool => $this->snapshot->finishRun($tenant, $id, $holder, $this->clock->now(), count($zones), $run->records));
            if (!$finished) {
                throw new RefreshLeaseLost();
            }
        } catch (RefreshLeaseLost $lost) {
            if ($lost->connectionGone) {
                // Removed during the run: nothing more is written and nothing is sent again.
                $this->logger?->info('DNS kit refresh stopped: the connection is no longer active.', ['connection' => $id->value]);

                return RefreshReport::skipped($id, RefreshReport::SKIP_CONNECTION);
            }
            $this->logger?->warning('DNS kit refresh lost its lease to another run.', ['connection' => $id->value]);
            $this->resendIfRequested($tenant, $id, $started);

            return RefreshReport::skipped($id, RefreshReport::SKIP_RUNNING);
        } catch (DnsKitException|ConcurrencyConflict $e) {
            $report = $this->failed($context, $record, $run, $e);
            $this->resendIfRequested($tenant, $id, $started);

            return $report;
        } catch (Throwable $e) {
            $this->failed($context, $record, $run, new DnsProviderResponseException([], 0, DnsProviderResponseException::UNEXPECTED), $e);
            $this->resendIfRequested($tenant, $id, $started);

            throw $e;
        }

        $now      = $this->clock->now();
        $duration = max(0, (int) (((float) $now->format('U.u') - (float) $started->format('U.u')) * 1000));
        $this->logWarnings($id, $run->warnings);
        $this->events->publish(new DnsSnapshotRefreshed($tenant, $context->actor, $id, $now, count($zones), $run->records, $run->added, $run->changed, $run->removed, $duration, $run->warnings));
        $this->resendIfRequested($tenant, $id, $started);

        return new RefreshReport($id, RefreshOutcome::Refreshed, null, null, count($zones), $run->records, $run->added, $run->changed, $run->removed, $duration, $run->warnings);
    }

    /**
     * Logs what a good run skipped (codes, types, sections, reasons and counts only): a warning when an object could
     * not be read, else a notice.
     *
     * @param list<SnapshotWarning> $warnings
     */
    private function logWarnings(ConnectionId $connection, array $warnings): void
    {
        if ($warnings === []) {
            return;
        }
        $malformed = false;
        foreach ($warnings as $warning) {
            $malformed = $malformed || in_array($warning->code, [SnapshotWarning::RECORD_MALFORMED, SnapshotWarning::ZONE_MALFORMED], true);
        }
        $this->logger?->log($malformed ? 'warning' : 'notice', 'DNS kit refresh skipped provider objects.', ['connection' => $connection->value, 'warnings' => array_map(static fn (SnapshotWarning $w): array => $w->toArray(), $warnings)]);
    }

    /**
     * The whole zone list (paged, capped).
     *
     * @throws DnsKitException
     *
     * @return list<Zone>
     */
    private function fetchZones(DnsProviderInterface $provider, #[SensitiveParameter] DnsApiToken $token, RefreshRun $run, DnsKitSettings $settings): array
    {
        $zones  = [];
        $cursor = null;
        do {
            $this->call($run, 1);
            $page = $provider->listZones($token, $cursor);
            foreach ($page->items as $zone) {
                $zones[] = $zone;
            }
            $run->warnings = SnapshotWarning::merge($run->warnings, $page->warnings);
            if (count($zones) > $settings->maxZonesPerConnection) {
                throw new DnsLimitExceededException();
            }
            $cursor = $page->nextCursor;
        } while ($cursor !== null);

        return $zones;
    }

    /**
     * Fetches one zone's enrichments and records, then applies and sweeps them.
     *
     * @throws DnsKitException
     * @throws ConcurrencyConflict
     * @throws RefreshLeaseLost
     */
    private function refreshZone(DnsProviderInterface $provider, #[SensitiveParameter] DnsApiToken $token, Zone $zone, RefreshRun $run, DnsKitSettings $settings): void
    {
        $tenant     = $run->tenant;
        $run->phase = RefreshPhase::Details;
        $this->call($run, 2);
        $details    = $provider->zoneDetails($token, $zone);
        $run->phase = RefreshPhase::Records;
        $records    = [];
        $warnings   = $details->warnings;
        $cursor     = null;
        do {
            $this->call($run, 1);
            $page = $provider->listRecords($token, $zone->id, $cursor);
            foreach ($page->items as $item) {
                $records[] = $item;
            }
            $warnings = SnapshotWarning::merge($warnings, $page->warnings);
            if (count($records) > $settings->maxRecordsPerZone) {
                throw new DnsLimitExceededException();
            }
            $cursor = $page->nextCursor;
        } while ($cursor !== null);
        $details       = new ZoneDetails($details->zone, $details->sslMode, $details->registrarExpiresOn, $details->gaps, $warnings);
        $run->warnings = SnapshotWarning::merge($run->warnings, $warnings);

        $run->phase = RefreshPhase::Apply;
        $applied    = $this->unit($run, fn (): ?array => $this->snapshot->applyZone($tenant, $run->connection, $details, $run->generation, $run->fetchStartedAt, $this->clock->now()));
        if ($applied === null) {
            // A local write after the fetch began holds the zone: its own follow-up refresh settles it.
            return;
        }
        [$zoneId, $change] = $applied;
        $run->added += $change === 'added' ? 1 : 0;
        $run->changed += $change === 'changed' ? 1 : 0;
        foreach (array_chunk($records, self::CHUNK) as $batch) {
            /** @var list<DnsRecord> $batch */
            $counts = $this->unit($run, fn (): array => $this->snapshot->applyRecords($tenant, $run->connection, $zoneId, $batch, $run->generation, $run->fetchStartedAt, $this->clock->now()));
            $run->added += $counts['added'];
            $run->changed += $counts['changed'];
        }
        do {
            $swept = $this->unit($run, fn (): int => $this->snapshot->sweepRecords($tenant, $zoneId, $run->generation, $run->fetchStartedAt, self::CHUNK));
            $run->removed += $swept;
        } while ($swept === self::CHUNK);
        $run->records += $this->unit($run, fn (): int => $this->snapshot->countRecords($tenant, $zoneId));
    }

    /**
     * Books provider calls with the pacer and extends the lease every {@see self::EXTEND_EVERY} calls.
     *
     * @throws RefreshLeaseLost
     * @throws ConcurrencyConflict
     */
    private function call(RefreshRun $run, int $cost): void
    {
        $run->pacer->take($cost);
        if ($run->pacer->calls() - $run->extendedAt < self::EXTEND_EVERY) {
            return;
        }
        $run->extendedAt = $run->pacer->calls();
        $until           = $this->clock->now()->modify('+' . $this->settings->settings()->leaseSeconds . ' seconds');
        if (!$this->runner->write(fn (): bool => $this->snapshot->extendLease($run->tenant, $run->connection, $run->holder, $until))) {
            throw new RefreshLeaseLost();
        }
    }

    /**
     * Runs an apply unit that first locks the connection row and checks it is still active, then that the run still
     * holds the lease (either failing throws {@see RefreshLeaseLost} from inside the unit, which rolls it back).
     *
     * @template T
     *
     * @param callable(): T $work
     *
     * @throws ConcurrencyConflict
     *
     * @return T
     */
    private function unit(RefreshRun $run, callable $work): mixed
    {
        // @igor-ignore - the runner calls the closure once per attempt and keeps nothing.
        return $this->runner->write(function () use ($run, $work): mixed {
            // The connection row is locked first (the order of every write's bookkeeping): a removal commits before
            // this unit or waits for it, so the purge never runs beside it (ZGB-L2).
            $status = $this->connections->lock($run->tenant, $run->connection);
            if ($status === ConnectionStatus::Invalid) {
                // Its token was found invalid meanwhile: the run fails (recorded with its code), the lease is freed (ZGE-I1).
                throw new DnsAuthenticationException();
            }
            if ($status !== ConnectionStatus::Active) {
                throw new RefreshLeaseLost(true);
            }
            if (!$this->snapshot->holdsLease($run->tenant, $run->connection, $run->holder)) {
                // Thrown inside the unit: it rolls back and is not replayed (not a lock conflict).
                throw new RefreshLeaseLost();
            }

            return $work();
        });
    }

    /**
     * Locks the connection row for the rest of the unit and tells whether it is still active (ZGB-L2): a connection
     * marked `removing` (or invalid) gets no state, lease or snapshot row from a request or a run that loaded it
     * earlier, so a refresh racing a purge never leaves orphan rows.
     */
    private function activeLocked(TenantRef $tenant, ConnectionId $connection): bool
    {
        return $this->connections->lock($tenant, $connection) === ConnectionStatus::Active;
    }

    /**
     * Records a failed run, marks a refused token invalid, publishes the failure (event and audit entry). The log line
     * and the detail carry the exception class and a static reason (0.3.1); the log line also the kit's own message
     * (static texts). An exception that is not the kit's (`$cause`) gives its class only, never its message.
     */
    private function failed(DnsCommandContext $context, ConnectionRecord $record, RefreshRun $run, DnsKitException|ConcurrencyConflict $failure, ?Throwable $cause = null): RefreshReport
    {
        $phase  = $run->phase;
        $tenant = $context->tenant;
        $code   = $failure instanceof DnsKitException ? $failure->errorCode() : ($failure->committed ? 'CONFLICT_002' : 'CONFLICT_001');
        $class  = ExceptionClass::of($cause ?? $failure);
        $detail = ['phase' => $phase->value] + $this->detail($failure) + ['exception_class' => $class];
        $now    = $this->clock->now();

        try {
            // @igor-ignore - the runner calls the closure once per attempt and keeps nothing.
            $this->runner->write(function () use ($tenant, $record, $run, $now, $code, $detail, $failure): void {
                // The connection row first, like every other unit of the run (one lock order, no deadlock).
                $this->connections->lock($tenant, $record->id);
                $this->snapshot->failRun($tenant, $record->id, $run->holder, $now, $code, $detail);
                if ($failure instanceof DnsAuthenticationException) {
                    $this->connections->markInvalid($tenant, $record->id, $now);
                }
            });
        } catch (ConcurrencyConflict) {
            $this->logger?->warning('DNS kit could not record a failed refresh (lock conflict).', ['connection' => $record->id->value, 'error_code' => $code]);
        }
        $transient = $failure instanceof ConcurrencyConflict || $failure->isTransient();
        $this->logger?->warning('DNS kit refresh failed.', [
            'connection'      => $record->id->value,
            'error_code'      => $code,
            'phase'           => $phase->value,
            'exception_class' => $class,
            'reason'          => $detail['reason'] ?? null,
            'http_status'     => $detail['http_status'] ?? null,
            'provider_codes'  => $detail['provider_codes'] ?? null,
            'message'         => !$cause instanceof Throwable && $failure instanceof DnsKitException ? $failure->getMessage() : null,
        ]);

        try {
            $this->writes->publish(new DnsSnapshotRefreshFailed($tenant, $context->actor, $record->id, $now, $code, $phase, $transient));
        } catch (Throwable $e) {
            $this->logger?->error('DNS kit could not publish a failed refresh.', ['exception_class' => ExceptionClass::of($e)]);
        }

        return new RefreshReport($record->id, RefreshOutcome::Failed, null, $code, 0, $run->records, $run->added, $run->changed, $run->removed);
    }

    /**
     * Sends a request made while the run was going on (the run cleared the pending one when it took the lease), after
     * a good, failed or lost run alike (ZFY-F7). Best effort.
     */
    private function resendIfRequested(TenantRef $tenant, ConnectionId $connection, DateTimeImmutable $started): void
    {
        try {
            $state = $this->snapshot->state($tenant, $connection);
            if ($state instanceof RefreshStateView && $state->requestedAt instanceof DateTimeImmutable && $state->requestedAt->getTimestamp() >= $started->getTimestamp()) {
                $this->queue->enqueue($tenant, $connection, RefreshReason::FollowUp);
            }
        } catch (Throwable $e) {
            $this->logger?->warning('DNS kit could not send a request made during a refresh.', ['exception_class' => ExceptionClass::of($e)]);
        }
    }

    /**
     * The failure detail kept in the state (HTTP status, provider numeric codes, reason; never a body or message).
     *
     * @return array<string, int|list<int>|string|null>
     */
    private function detail(DnsKitException|ConcurrencyConflict $failure): array
    {
        return match (true) {
            $failure instanceof DnsProviderResponseException    => ['http_status' => $failure->status, 'provider_codes' => $failure->providerCodes, 'reason' => $failure->reason],
            $failure instanceof DnsProviderUnavailableException => ['http_status' => $failure->status, 'reason' => $failure->reason],
            $failure instanceof DnsValidationException          => ['reason' => $failure->reason, 'provider_codes' => $failure->providerCodes],
            default                                             => [],
        };
    }
}
