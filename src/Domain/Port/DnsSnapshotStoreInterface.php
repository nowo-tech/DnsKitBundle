<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Port;

use DateTimeImmutable;
use Nowo\DnsKitBundle\Domain\Dto\DnsRecord;
use Nowo\DnsKitBundle\Domain\Dto\PageRequest;
use Nowo\DnsKitBundle\Domain\Dto\RecordFilter;
use Nowo\DnsKitBundle\Domain\Dto\RecordSnapshotView;
use Nowo\DnsKitBundle\Domain\Dto\RefreshStateView;
use Nowo\DnsKitBundle\Domain\Dto\SnapshotPage;
use Nowo\DnsKitBundle\Domain\Dto\Zone;
use Nowo\DnsKitBundle\Domain\Dto\ZoneDetails;
use Nowo\DnsKitBundle\Domain\Dto\ZoneFilter;
use Nowo\DnsKitBundle\Domain\Dto\ZoneSnapshotView;
use Nowo\DnsKitBundle\Domain\Value\ConnectionId;
use Nowo\DnsKitBundle\Domain\Value\ProviderRecordId;
use Nowo\DnsKitBundle\Domain\Value\ProviderZoneId;
use Nowo\DnsKitBundle\Domain\Value\TenantRef;
use Nowo\DnsKitBundle\Domain\Value\ZoneSnapshotId;

/**
 * The snapshot (0.2.0, contract sections 6.2 and 9): tables `<prefix>dns_zone_snapshot`, `<prefix>dns_record_snapshot`
 * and `<prefix>dns_refresh_state`. Every read is scoped by tenant with a byte-exact re-check (REQ-SEC-006); every
 * write runs inside the caller's write unit ({@see DnsWriteRunnerInterface}) and never calls a provider.
 *
 * The refresh rules: a run holds the lease of its connection's state row and stamps the rows it saw with its
 * generation; a zone written locally (`local_written_at`) at or after the run's fetch start is left as it is (zone
 * row, records and sweep), so a refresh never reverts a newer write; rows not seen by a complete fetch are swept
 * (records deleted, zones tombstoned).
 */
interface DnsSnapshotStoreInterface
{
    /**
     * Creates the connection's refresh state row when it is missing (idempotent; a concurrent insert is not an error).
     * The caller locks the connection row first and calls it only for an active connection (ZGB-L2), so a purged
     * connection never gets its state back.
     */
    public function ensureState(TenantRef $tenant, ConnectionId $connection): void;

    /**
     * Takes the refresh lease when it is free or expired: status running, generation + 1, the pending request
     * cleared, `last_attempt_at`. Returns the run's generation, or null when another run holds the lease.
     */
    public function lease(TenantRef $tenant, ConnectionId $connection, string $holder, DateTimeImmutable $now, DateTimeImmutable $until): ?int;

    /**
     * Extends the lease of the holder; false when another run took it over.
     */
    public function extendLease(TenantRef $tenant, ConnectionId $connection, string $holder, DateTimeImmutable $until): bool;

    /**
     * Locks the state row (`FOR UPDATE`) and tells whether the holder still holds the lease: each apply unit starts
     * with it, so a run that lost its lease never writes again.
     */
    public function holdsLease(TenantRef $tenant, ConnectionId $connection, string $holder): bool;

    /**
     * Ends a good run of the holder: status ok, `last_success_at`, the counts, the lease cleared. False when the
     * holder lost the lease.
     */
    public function finishRun(TenantRef $tenant, ConnectionId $connection, string $holder, DateTimeImmutable $now, int $zoneCount, int $recordCount): bool;

    /**
     * Ends a failed run of the holder: status failed, error code, time and detail, the lease cleared. False when the
     * holder lost the lease.
     *
     * @param array<string, int|list<int>|string|null> $detail phase, HTTP status, provider numeric codes (never a body)
     */
    public function failRun(TenantRef $tenant, ConnectionId $connection, string $holder, DateTimeImmutable $now, string $errorCode, array $detail): bool;

    /**
     * Records a refresh request (`requested_at`). True when no request was pending since `$debounceBefore`: the
     * caller then sends one message; false when a pending request already covers it.
     */
    public function request(TenantRef $tenant, ConnectionId $connection, DateTimeImmutable $now, DateTimeImmutable $debounceBefore): bool;

    /**
     * The connection's refresh state, or null when it never had one.
     */
    public function state(TenantRef $tenant, ConnectionId $connection): ?RefreshStateView;

    /**
     * The refresh states of the tenant's connections.
     *
     * @return list<RefreshStateView>
     */
    public function states(TenantRef $tenant): array;

    /**
     * Active connections of every tenant to refresh, by connection id after `$afterId` (keyset paging); only those
     * with a pending request when `$requestedOnly`.
     *
     * @return list<array{0: TenantRef, 1: ConnectionId}>
     */
    public function targets(bool $requestedOnly, ?string $afterId, int $limit): array;

    /**
     * Upserts a zone a run fetched (with its enrichments) and stamps it with the generation; a tombstone the provider
     * lists again comes back. Null when a local write at or after `$fetchStartedAt` holds the zone (the run then
     * leaves its records alone too), else the row id and whether it was `added`, `changed` or `same`.
     *
     * @return array{0: ZoneSnapshotId, 1: 'added'|'changed'|'same'}|null
     */
    public function applyZone(TenantRef $tenant, ConnectionId $connection, ZoneDetails $details, int $generation, DateTimeImmutable $fetchStartedAt, DateTimeImmutable $now): ?array;

    /**
     * Upserts a batch of a zone's fetched records and stamps them with the generation (a row written locally at or
     * after `$fetchStartedAt` is kept as it is).
     *
     * @param list<DnsRecord> $records
     *
     * @return array{added: int, changed: int}
     */
    public function applyRecords(TenantRef $tenant, ConnectionId $connection, ZoneSnapshotId $zone, array $records, int $generation, DateTimeImmutable $fetchStartedAt, DateTimeImmutable $now): array;

    /**
     * Deletes up to `$limit` records of the zone the generation did not see (rows written locally at or after
     * `$fetchStartedAt` kept). Returns how many were deleted.
     */
    public function sweepRecords(TenantRef $tenant, ZoneSnapshotId $zone, int $generation, DateTimeImmutable $fetchStartedAt, int $limit): int;

    /**
     * Stores the zone's record count (from its rows) and returns it.
     */
    public function countRecords(TenantRef $tenant, ZoneSnapshotId $zone): int;

    /**
     * Tombstones the connection's live zones the generation did not see (zones written locally at or after
     * `$fetchStartedAt` kept). Returns how many.
     */
    public function sweepZones(TenantRef $tenant, ConnectionId $connection, int $generation, DateTimeImmutable $fetchStartedAt, DateTimeImmutable $now): int;

    /**
     * Upserts a zone after a local create (`local_written_at`, version + 1, tombstone cleared).
     */
    public function writeZone(TenantRef $tenant, ConnectionId $connection, Zone $zone, DateTimeImmutable $now): void;

    /**
     * Tombstones a zone after a local delete (its records are kept with it). Returns its record count, or null when
     * the zone is not in the snapshot.
     */
    public function tombstoneZone(TenantRef $tenant, ConnectionId $connection, ProviderZoneId $zone, DateTimeImmutable $now): ?int;

    /**
     * Upserts a record after a local create or update and marks its zone written (nothing when the zone is not in the
     * snapshot: the follow-up refresh adds both).
     */
    public function writeRecord(TenantRef $tenant, ConnectionId $connection, DnsRecord $record, DateTimeImmutable $now): void;

    /**
     * Deletes a record after a local delete and marks its zone written.
     */
    public function removeRecord(TenantRef $tenant, ConnectionId $connection, ProviderZoneId $zone, ProviderRecordId $record, DateTimeImmutable $now): void;

    /**
     * The version of the zone's live row (the `expectedVersion` check), or null when it is not in the snapshot.
     */
    public function zoneVersion(TenantRef $tenant, ConnectionId $connection, ProviderZoneId $zone): ?int;

    /**
     * The version of the record's row, or null when it is not in the snapshot.
     */
    public function recordVersion(TenantRef $tenant, ConnectionId $connection, ProviderZoneId $zone, ProviderRecordId $record): ?int;

    /**
     * A page of the tenant's zones (connections being removed left out), by name.
     *
     * @return SnapshotPage<ZoneSnapshotView>
     */
    public function zones(TenantRef $tenant, ZoneFilter $filter, PageRequest $page, DateTimeImmutable $now): SnapshotPage;

    /**
     * The tenant's zone, or null (missing, foreign, or its connection is being removed).
     */
    public function zone(TenantRef $tenant, ZoneSnapshotId $zone): ?ZoneSnapshotView;

    /**
     * A page of the zone's records, by name, type and content.
     *
     * @return SnapshotPage<RecordSnapshotView>
     */
    public function records(TenantRef $tenant, ZoneSnapshotId $zone, RecordFilter $filter, PageRequest $page): SnapshotPage;

    /**
     * Deletes up to `$limit` rows of the tombstones deleted before `$before` (their records first, then the zones).
     * Returns how many rows were deleted (0 when nothing is left).
     */
    public function purgeTombstones(DateTimeImmutable $before, int $limit): int;
}
