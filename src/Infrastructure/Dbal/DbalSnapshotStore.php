<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Infrastructure\Dbal;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Query\QueryBuilder;
use Nowo\DnsKitBundle\Domain\Dto\DnsRecord;
use Nowo\DnsKitBundle\Domain\Dto\PageRequest;
use Nowo\DnsKitBundle\Domain\Dto\RecordFilter;
use Nowo\DnsKitBundle\Domain\Dto\RecordSnapshotView;
use Nowo\DnsKitBundle\Domain\Dto\RefreshStateView;
use Nowo\DnsKitBundle\Domain\Dto\SnapshotPage;
use Nowo\DnsKitBundle\Domain\Dto\SnapshotWarning;
use Nowo\DnsKitBundle\Domain\Dto\Zone;
use Nowo\DnsKitBundle\Domain\Dto\ZoneDetails;
use Nowo\DnsKitBundle\Domain\Dto\ZoneFilter;
use Nowo\DnsKitBundle\Domain\Dto\ZoneSnapshotView;
use Nowo\DnsKitBundle\Domain\Enum\ConnectionStatus;
use Nowo\DnsKitBundle\Domain\Enum\EnrichmentGap;
use Nowo\DnsKitBundle\Domain\Enum\RecordType;
use Nowo\DnsKitBundle\Domain\Enum\RefreshStatus;
use Nowo\DnsKitBundle\Domain\Enum\SslMode;
use Nowo\DnsKitBundle\Domain\Enum\ZoneStatus;
use Nowo\DnsKitBundle\Domain\Enum\ZoneType;
use Nowo\DnsKitBundle\Domain\Port\DnsIdGeneratorInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsSnapshotStoreInterface;
use Nowo\DnsKitBundle\Domain\Value\ConnectionId;
use Nowo\DnsKitBundle\Domain\Value\ProviderRecordId;
use Nowo\DnsKitBundle\Domain\Value\ProviderZoneId;
use Nowo\DnsKitBundle\Domain\Value\TenantRef;
use Nowo\DnsKitBundle\Domain\Value\ZoneName;
use Nowo\DnsKitBundle\Domain\Value\ZoneSnapshotId;

use function array_diff_key;
use function array_is_list;
use function array_map;
use function array_values;
use function count;
use function implode;
use function in_array;
use function is_array;
use function is_bool;
use function is_int;
use function is_string;
use function ksort;
use function mb_substr;
use function preg_match;
use function str_replace;
use function strtolower;

/**
 * {@see DnsSnapshotStoreInterface} on DBAL (tables `<prefix>dns_zone_snapshot`, `<prefix>dns_record_snapshot`,
 * `<prefix>dns_refresh_state`). Bound parameters only; every row read by key is re-checked byte for byte in PHP
 * (REQ-SEC-006). Upserts read the row by its unique key with `FOR UPDATE`, then update it, or insert under a
 * savepoint (a concurrent insert of the same key is taken as "already there", never an aborted transaction on
 * PostgreSQL). Instants are stored to the second; "written locally at or after the fetch start" compares at that
 * precision, so a write in the same second as a fetch start is kept (the safe side). Stateless.
 */
final readonly class DbalSnapshotStore implements DnsSnapshotStoreInterface
{
    /** The zone columns read into a view. */
    private const ZONE_COLUMNS = ['id', 'tenant_id', 'connection_id', 'provider_zone_id', 'name', 'status', 'paused', 'zone_type', 'plan_name', 'name_servers', 'original_name_servers', 'original_registrar', 'account_id', 'account_name', 'ssl_mode', 'registrar_expires_on', 'gaps', 'record_count', 'provider_created_on', 'provider_modified_on', 'activated_on', 'deleted_at', 'version'];

    /** The record columns read into a view. */
    private const RECORD_COLUMNS = ['id', 'tenant_id', 'zone_snapshot_id', 'provider_record_id', 'record_type', 'name', 'content', 'ttl', 'proxied', 'proxiable', 'priority', 'comment', 'provider_modified_on', 'version'];

    /** The state columns read into a view. */
    private const STATE_COLUMNS = ['connection_id', 'tenant_id', 'status', 'generation', 'lease_until', 'last_attempt_at', 'last_success_at', 'last_error_code', 'last_error_at', 'last_error_detail', 'requested_at', 'zone_count', 'record_count', 'version'];

    /** The record fields compared to tell a changed record from an unchanged one. */
    private const RECORD_DIFF = ['record_type', 'name', 'content', 'ttl', 'proxied', 'proxiable', 'priority', 'comment'];

    /** Key of a zone's warnings inside its `gaps` JSON (0.3.1). */
    private const WARNINGS_KEY = '_warnings';

    /** The zone fields compared to tell a changed zone from an unchanged one. */
    private const ZONE_DIFF = ['name', 'status', 'paused', 'zone_type', 'plan_name', 'name_servers', 'original_name_servers', 'original_registrar', 'account_id', 'account_name', 'ssl_mode', 'registrar_expires_on', 'gaps'];

    /** Longest stored comment in characters. */
    private const COMMENT = 100;

    /** Longest stored free text (plan, registrar, account name) in characters. */
    private const TEXT = 64;

    /**
     * Wires the connection, the table names and the id generator.
     */
    public function __construct(private Connection $connection, private TableNames $tables, private DnsIdGeneratorInterface $ids)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function ensureState(TenantRef $tenant, ConnectionId $connection): void
    {
        if ($this->stateRow($tenant, $connection, false) !== null) {
            return;
        }
        $this->insertOrIgnore($this->tables->refreshState(), [
            'connection_id' => $connection->value, 'tenant_id' => $tenant->value, 'status' => RefreshStatus::Idle->value, 'generation' => 0,
            'lease_until'   => null, 'lease_holder' => null, 'last_attempt_at' => null, 'last_success_at' => null, 'last_error_code' => null,
            'last_error_at' => null, 'last_error_detail' => null, 'requested_at' => null, 'zone_count' => 0, 'record_count' => 0, 'version' => 1,
        ]);
    }

    /**
     * {@inheritDoc}
     */
    public function lease(TenantRef $tenant, ConnectionId $connection, string $holder, DateTimeImmutable $now, DateTimeImmutable $until): ?int
    {
        $taken = $this->connection->executeStatement(
            'UPDATE ' . $this->tables->refreshState() . ' SET status = ?, lease_until = ?, lease_holder = ?, generation = generation + 1, last_attempt_at = ?, requested_at = NULL, version = version + 1'
            . ' WHERE connection_id = ? AND tenant_id = ? AND (lease_until IS NULL OR lease_until < ?)',
            [RefreshStatus::Running->value, DbalValues::instant($until), $holder, DbalValues::instant($now), $connection->value, $tenant->value, DbalValues::instant($now)],
        );
        $row = $taken === 1 ? $this->stateRow($tenant, $connection, false) : null;

        return $row !== null && ($row['lease_holder'] ?? null) === $holder ? DbalValues::int($row['generation'] ?? null) : null;
    }

    /**
     * {@inheritDoc}
     */
    public function extendLease(TenantRef $tenant, ConnectionId $connection, string $holder, DateTimeImmutable $until): bool
    {
        return $this->connection->executeStatement(
            // version + 1: MySQL counts changed rows only, and the same lease_until twice would read as a lost lease.
            'UPDATE ' . $this->tables->refreshState() . ' SET lease_until = ?, version = version + 1 WHERE connection_id = ? AND tenant_id = ? AND lease_holder = ?',
            [DbalValues::instant($until), $connection->value, $tenant->value, $holder],
        ) === 1;
    }

    /**
     * {@inheritDoc}
     */
    public function holdsLease(TenantRef $tenant, ConnectionId $connection, string $holder): bool
    {
        $row = $this->stateRow($tenant, $connection, true);

        return $row !== null && ($row['lease_holder'] ?? null) === $holder;
    }

    /**
     * {@inheritDoc}
     */
    public function finishRun(TenantRef $tenant, ConnectionId $connection, string $holder, DateTimeImmutable $now, int $zoneCount, int $recordCount): bool
    {
        return $this->connection->executeStatement(
            'UPDATE ' . $this->tables->refreshState() . ' SET status = ?, last_success_at = ?, zone_count = ?, record_count = ?, lease_until = NULL, lease_holder = NULL, version = version + 1'
            . ' WHERE connection_id = ? AND tenant_id = ? AND lease_holder = ?',
            [RefreshStatus::Ok->value, DbalValues::instant($now), $zoneCount, $recordCount, $connection->value, $tenant->value, $holder],
        ) === 1;
    }

    /**
     * {@inheritDoc}
     */
    public function failRun(TenantRef $tenant, ConnectionId $connection, string $holder, DateTimeImmutable $now, string $errorCode, array $detail): bool
    {
        return $this->connection->executeStatement(
            'UPDATE ' . $this->tables->refreshState() . ' SET status = ?, last_error_code = ?, last_error_at = ?, last_error_detail = ?, lease_until = NULL, lease_holder = NULL, version = version + 1'
            . ' WHERE connection_id = ? AND tenant_id = ? AND lease_holder = ?',
            [RefreshStatus::Failed->value, $errorCode, DbalValues::instant($now), DbalValues::json($detail), $connection->value, $tenant->value, $holder],
        ) === 1;
    }

    /**
     * {@inheritDoc}
     */
    public function request(TenantRef $tenant, ConnectionId $connection, DateTimeImmutable $now, DateTimeImmutable $debounceBefore): bool
    {
        $recorded = $this->connection->executeStatement(
            'UPDATE ' . $this->tables->refreshState() . ' SET requested_at = ? WHERE connection_id = ? AND tenant_id = ? AND (requested_at IS NULL OR requested_at < ?)',
            [DbalValues::instant($now), $connection->value, $tenant->value, DbalValues::instant($debounceBefore)],
        ) === 1;
        if (!$recorded) {
            return false;
        }
        $row   = $this->stateRow($tenant, $connection, false);
        $until = DbalValues::readInstant($row['lease_until'] ?? null);

        // A running run sends the request again when it ends: no second message now.
        return !$until instanceof DateTimeImmutable || !($until >= DbalValues::readInstant(DbalValues::instant($now)));
    }

    /**
     * {@inheritDoc}
     */
    public function state(TenantRef $tenant, ConnectionId $connection): ?RefreshStateView
    {
        $row = $this->stateRow($tenant, $connection, false);

        return $row !== null ? $this->hydrateState($row) : null;
    }

    /**
     * {@inheritDoc}
     */
    public function states(TenantRef $tenant): array
    {
        $states = [];
        foreach ($this->connection->fetchAllAssociative('SELECT ' . implode(', ', self::STATE_COLUMNS) . ' FROM ' . $this->tables->refreshState() . ' WHERE tenant_id = ? ORDER BY connection_id', [$tenant->value]) as $row) {
            if (($row['tenant_id'] ?? null) === $tenant->value) {
                $states[] = $this->hydrateState($row);
            }
        }

        return $states;
    }

    /**
     * {@inheritDoc}
     */
    public function targets(bool $requestedOnly, ?string $afterId, int $limit): array
    {
        $qb = $this->connection->createQueryBuilder()->select('c.tenant_id', 'c.id')->from($this->tables->connection(), 'c')
            ->where('c.status = :active')->setParameter('active', ConnectionStatus::Active->value)
            ->orderBy('c.id')->setMaxResults($limit);
        if ($requestedOnly) {
            $qb->innerJoin('c', $this->tables->refreshState(), 's', 's.connection_id = c.id AND s.tenant_id = c.tenant_id AND s.requested_at IS NOT NULL');
        }
        if ($afterId !== null) {
            $qb->andWhere('c.id > :after')->setParameter('after', $afterId);
        }
        $targets = [];
        foreach ($qb->executeQuery()->fetchAllAssociative() as $row) {
            $tenant = DbalValues::string($row['tenant_id'] ?? null);
            $id     = DbalValues::string($row['id'] ?? null);
            if ($tenant !== null && $id !== null && ConnectionId::isValid($id)) {
                $targets[] = [new TenantRef($tenant), new ConnectionId($id)];
            }
        }

        return $targets;
    }

    /**
     * {@inheritDoc}
     */
    public function applyZone(TenantRef $tenant, ConnectionId $connection, ZoneDetails $details, int $generation, DateTimeImmutable $fetchStartedAt, DateTimeImmutable $now): ?array
    {
        $zone   = $details->zone;
        $values = $this->zoneValues($zone) + [
            'ssl_mode'             => $details->sslMode?->value,
            'registrar_expires_on' => DbalValues::instant($details->registrarExpiresOn),
            'gaps'                 => DbalValues::json($this->gapsJson($details)),
        ];
        $existing = $this->zoneRow($tenant, $connection, $zone->id, true);
        if ($existing === null) {
            $id = $this->ids->next();
            $this->insertOrIgnore($this->tables->zoneSnapshot(), ['id' => $id, 'tenant_id' => $tenant->value, 'connection_id' => $connection->value] + $values + [
                'record_count' => 0, 'local_written_at' => null, 'seen_generation' => $generation, 'deleted_at' => null, 'version' => 1,
            ], ['paused' => ParameterType::BOOLEAN]);
            $row = $this->zoneRow($tenant, $connection, $zone->id, true);
            if ($row === null || ($row['id'] ?? null) !== $id) {
                // A concurrent local write inserted the zone first: it holds the row.
                return null;
            }

            return [new ZoneSnapshotId($id), 'added'];
        }
        if ($this->writtenSince($existing, $fetchStartedAt)) {
            return null;
        }
        $changed = $existing['deleted_at'] !== null || $this->differs(['gaps' => $this->gapsWithoutWarnings($existing['gaps'] ?? null)] + $existing, ['gaps' => $this->gapsWithoutWarnings($values['gaps'])] + $values, self::ZONE_DIFF);
        $set     = $values + ['seen_generation' => $generation, 'deleted_at' => null];
        $this->updateRow($this->tables->zoneSnapshot(), $set, $this->id($existing), $changed, ['paused' => ParameterType::BOOLEAN]);

        return [new ZoneSnapshotId($this->id($existing)), $changed ? 'changed' : 'same'];
    }

    /**
     * {@inheritDoc}
     */
    public function applyRecords(TenantRef $tenant, ConnectionId $connection, ZoneSnapshotId $zone, array $records, int $generation, DateTimeImmutable $fetchStartedAt, DateTimeImmutable $now): array
    {
        $counts = ['added' => 0, 'changed' => 0];
        if ($records === []) {
            return $counts;
        }
        $existing = [];
        $rows     = $this->connection->fetchAllAssociative(
            'SELECT id, tenant_id, zone_snapshot_id, provider_record_id, ' . implode(', ', self::RECORD_DIFF) . ', local_written_at FROM ' . $this->tables->recordSnapshot()
            . ' WHERE zone_snapshot_id = ? AND provider_record_id IN (?)' . $this->forUpdate(),
            [$zone->value, array_map(static fn (DnsRecord $record): string => $record->id->value, $records)],
            [ParameterType::STRING, ArrayParameterType::STRING],
        );
        foreach ($rows as $row) {
            if (($row['tenant_id'] ?? null) === $tenant->value && ($row['zone_snapshot_id'] ?? null) === $zone->value && is_string($row['provider_record_id'] ?? null)) {
                $existing[$row['provider_record_id']] = $row;
            }
        }
        foreach ($records as $record) {
            $values = $this->recordValues($record);
            $row    = $existing[$record->id->value] ?? null;
            if ($row === null) {
                $inserted = $this->insertOrIgnore($this->tables->recordSnapshot(), ['id' => $this->ids->next(), 'tenant_id' => $tenant->value, 'connection_id' => $connection->value, 'zone_snapshot_id' => $zone->value, 'provider_record_id' => $record->id->value] + $values + [
                    'local_written_at' => null, 'seen_generation' => $generation, 'version' => 1,
                ], $this->recordTypes());
                $counts['added'] += $inserted ? 1 : 0;

                continue;
            }
            if ($this->writtenSince($row, $fetchStartedAt)) {
                continue;
            }
            $changed = $this->differs($row, $values, self::RECORD_DIFF);
            $this->updateRow($this->tables->recordSnapshot(), $values + ['seen_generation' => $generation], $this->id($row), $changed, $this->recordTypes());
            $counts['changed'] += $changed ? 1 : 0;
        }

        return $counts;
    }

    /**
     * {@inheritDoc}
     */
    public function sweepRecords(TenantRef $tenant, ZoneSnapshotId $zone, int $generation, DateTimeImmutable $fetchStartedAt, int $limit): int
    {
        $ids = $this->ids(
            $this->connection->createQueryBuilder()->select('id')->from($this->tables->recordSnapshot())
                ->where('tenant_id = :tenant AND zone_snapshot_id = :zone AND seen_generation < :generation AND (local_written_at IS NULL OR local_written_at < :started)')
                ->setParameter('tenant', $tenant->value)->setParameter('zone', $zone->value)
                ->setParameter('generation', $generation, ParameterType::INTEGER)->setParameter('started', DbalValues::instant($fetchStartedAt))
                ->orderBy('id')->setMaxResults($limit),
        );

        return $this->deleteIds($this->tables->recordSnapshot(), $ids);
    }

    /**
     * {@inheritDoc}
     */
    public function countRecords(TenantRef $tenant, ZoneSnapshotId $zone): int
    {
        $count = $this->recordCount($tenant, $zone->value);
        $this->connection->executeStatement('UPDATE ' . $this->tables->zoneSnapshot() . ' SET record_count = ? WHERE id = ? AND tenant_id = ?', [$count, $zone->value, $tenant->value]);

        return $count;
    }

    /**
     * {@inheritDoc}
     */
    public function sweepZones(TenantRef $tenant, ConnectionId $connection, int $generation, DateTimeImmutable $fetchStartedAt, DateTimeImmutable $now): int
    {
        return (int) $this->connection->executeStatement(
            'UPDATE ' . $this->tables->zoneSnapshot() . ' SET deleted_at = ?, version = version + 1'
            . ' WHERE tenant_id = ? AND connection_id = ? AND deleted_at IS NULL AND seen_generation < ? AND (local_written_at IS NULL OR local_written_at < ?)',
            [DbalValues::instant($now), $tenant->value, $connection->value, $generation, DbalValues::instant($fetchStartedAt)],
            [ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, ParameterType::INTEGER, ParameterType::STRING],
        );
    }

    /**
     * {@inheritDoc}
     */
    public function writeZone(TenantRef $tenant, ConnectionId $connection, Zone $zone, DateTimeImmutable $now): void
    {
        $values   = $this->zoneValues($zone) + ['local_written_at' => DbalValues::instant($now), 'deleted_at' => null];
        $existing = $this->zoneRow($tenant, $connection, $zone->id, true);
        if ($existing === null && $this->insertOrIgnore($this->tables->zoneSnapshot(), ['id' => $this->ids->next(), 'tenant_id' => $tenant->value, 'connection_id' => $connection->value] + $values + [
            'ssl_mode' => null, 'registrar_expires_on' => null, 'gaps' => '{}', 'record_count' => 0, 'seen_generation' => 0, 'version' => 1,
        ], ['paused' => ParameterType::BOOLEAN])) {
            return;
        }
        // Present, or inserted by a refresh in between: write over it (a row of another tenant is never touched).
        $existing ??= $this->zoneRow($tenant, $connection, $zone->id, true);
        if ($existing !== null) {
            $this->updateRow($this->tables->zoneSnapshot(), $values, $this->id($existing), true, ['paused' => ParameterType::BOOLEAN]);
        }
    }

    /**
     * {@inheritDoc}
     */
    public function tombstoneZone(TenantRef $tenant, ConnectionId $connection, ProviderZoneId $zone, DateTimeImmutable $now): ?int
    {
        $row = $this->zoneRow($tenant, $connection, $zone, true);
        if ($row === null) {
            return null;
        }
        $this->connection->executeStatement(
            'UPDATE ' . $this->tables->zoneSnapshot() . ' SET deleted_at = ?, local_written_at = ?, version = version + 1 WHERE id = ? AND tenant_id = ?',
            [DbalValues::instant($now), DbalValues::instant($now), $row['id'], $tenant->value],
        );

        return $this->recordCount($tenant, $this->id($row));
    }

    /**
     * {@inheritDoc}
     */
    public function writeRecord(TenantRef $tenant, ConnectionId $connection, DnsRecord $record, DateTimeImmutable $now): void
    {
        $zone = $this->zoneRow($tenant, $connection, $record->zoneId, true);
        if ($zone === null || $zone['deleted_at'] !== null) {
            return;
        }
        $zoneId = $this->id($zone);
        $values = $this->recordValues($record) + ['local_written_at' => DbalValues::instant($now)];
        $row    = $this->recordRow($tenant, $zoneId, $record->id);
        if ($row !== null || !$this->insertOrIgnore($this->tables->recordSnapshot(), ['id' => $this->ids->next(), 'tenant_id' => $tenant->value, 'connection_id' => $connection->value, 'zone_snapshot_id' => $zoneId, 'provider_record_id' => $record->id->value] + $values + [
            'seen_generation' => 0, 'version' => 1,
        ], $this->recordTypes())) {
            // Present, or inserted by a refresh in between: write over it.
            $row ??= $this->recordRow($tenant, $zoneId, $record->id);
            if ($row !== null) {
                $this->updateRow($this->tables->recordSnapshot(), $values, $this->id($row), true, $this->recordTypes());
            }
        }
        $this->touchZone($tenant, $zoneId, $now);
    }

    /**
     * {@inheritDoc}
     */
    public function removeRecord(TenantRef $tenant, ConnectionId $connection, ProviderZoneId $zone, ProviderRecordId $record, DateTimeImmutable $now): void
    {
        $row = $this->zoneRow($tenant, $connection, $zone, true);
        if ($row === null) {
            return;
        }
        $zoneId = $this->id($row);
        $this->connection->executeStatement('DELETE FROM ' . $this->tables->recordSnapshot() . ' WHERE tenant_id = ? AND zone_snapshot_id = ? AND provider_record_id = ?', [$tenant->value, $zoneId, $record->value]);
        $this->touchZone($tenant, $zoneId, $now);
    }

    /**
     * {@inheritDoc}
     */
    public function zoneVersion(TenantRef $tenant, ConnectionId $connection, ProviderZoneId $zone): ?int
    {
        $row = $this->zoneRow($tenant, $connection, $zone, false);

        return $row !== null && $row['deleted_at'] === null ? DbalValues::int($row['version'] ?? null) : null;
    }

    /**
     * {@inheritDoc}
     */
    public function recordVersion(TenantRef $tenant, ConnectionId $connection, ProviderZoneId $zone, ProviderRecordId $record): ?int
    {
        $zoneRow = $this->zoneRow($tenant, $connection, $zone, false);
        $row     = $zoneRow !== null && $zoneRow['deleted_at'] === null ? $this->recordRow($tenant, $this->id($zoneRow), $record) : null;

        return $row !== null ? DbalValues::int($row['version'] ?? null) : null;
    }

    /**
     * {@inheritDoc}
     */
    public function zones(TenantRef $tenant, ZoneFilter $filter, PageRequest $page, DateTimeImmutable $now): SnapshotPage
    {
        $qb = $this->connection->createQueryBuilder()->from($this->tables->zoneSnapshot(), 'z')
            ->where('z.tenant_id = :tenant')->setParameter('tenant', $tenant->value)
            ->andWhere('z.connection_id IN (SELECT c.id FROM ' . $this->tables->connection() . ' c WHERE c.tenant_id = :tenant AND c.status <> :removing)')
            ->setParameter('removing', ConnectionStatus::Removing->value);
        if ($filter->connection instanceof ConnectionId) {
            $qb->andWhere('z.connection_id = :connection')->setParameter('connection', $filter->connection->value);
        }
        if ($filter->visibleConnections !== null) {
            if ($filter->visibleConnections === []) {
                return new SnapshotPage([], 0, $page);
            }
            $qb->andWhere('z.connection_id IN (:visible)')->setParameter('visible', array_map(static fn (ConnectionId $id): string => $id->value, $filter->visibleConnections), ArrayParameterType::STRING);
        }
        if ($filter->status instanceof ZoneStatus) {
            $qb->andWhere('z.status = :status')->setParameter('status', $filter->status->value);
        }
        if (!$filter->includeDeleted) {
            $qb->andWhere('z.deleted_at IS NULL');
        }
        if ($filter->expiringWithinDays !== null) {
            $qb->andWhere('z.registrar_expires_on IS NOT NULL AND z.registrar_expires_on <= :expires')->setParameter('expires', DbalValues::instant($now->modify('+' . $filter->expiringWithinDays . ' days')));
        }
        if ($filter->search !== '') {
            $qb->andWhere("z.name_key LIKE :search ESCAPE '!'")->setParameter('search', '%' . $this->like(strtolower(ZoneName::toAscii($filter->search) ?? $filter->search)) . '%');
        }
        $total = DbalValues::int((clone $qb)->select('COUNT(*)')->executeQuery()->fetchOne());
        $qb->select(...array_map(static fn (string $column): string => 'z.' . $column, self::ZONE_COLUMNS))
            ->orderBy('z.name_key')->addOrderBy('z.id')->setFirstResult($page->offset())->setMaxResults($page->perPage);
        $items = [];
        foreach ($qb->executeQuery()->fetchAllAssociative() as $row) {
            $view = ($row['tenant_id'] ?? null) === $tenant->value ? $this->hydrateZone($row) : null;
            if ($view instanceof ZoneSnapshotView) {
                $items[] = $view;
            }
        }

        return new SnapshotPage($items, $total, $page);
    }

    /**
     * {@inheritDoc}
     */
    public function zone(TenantRef $tenant, ZoneSnapshotId $zone): ?ZoneSnapshotView
    {
        $row = $this->connection->fetchAssociative(
            'SELECT ' . implode(', ', self::ZONE_COLUMNS) . ' FROM ' . $this->tables->zoneSnapshot() . ' WHERE tenant_id = ? AND id = ?'
            . ' AND connection_id IN (SELECT c.id FROM ' . $this->tables->connection() . ' c WHERE c.tenant_id = ? AND c.status <> ?)',
            [$tenant->value, $zone->value, $tenant->value, ConnectionStatus::Removing->value],
        );
        if ($row === false || ($row['tenant_id'] ?? null) !== $tenant->value || ($row['id'] ?? null) !== $zone->value) {
            return null;
        }

        return $this->hydrateZone($row);
    }

    /**
     * {@inheritDoc}
     */
    public function records(TenantRef $tenant, ZoneSnapshotId $zone, RecordFilter $filter, PageRequest $page): SnapshotPage
    {
        $qb = $this->connection->createQueryBuilder()->from($this->tables->recordSnapshot(), 'r')
            ->where('r.tenant_id = :tenant')->setParameter('tenant', $tenant->value)
            ->andWhere('r.zone_snapshot_id = :zone')->setParameter('zone', $zone->value);
        if ($filter->type instanceof RecordType) {
            $qb->andWhere('r.record_type = :type')->setParameter('type', $filter->type->value);
        }
        if ($filter->search !== '') {
            $qb->andWhere("(r.name_key LIKE :name ESCAPE '!' OR r.content LIKE :content ESCAPE '!')")
                ->setParameter('name', '%' . $this->like(strtolower($filter->search)) . '%')
                ->setParameter('content', '%' . $this->like($filter->search) . '%');
        }
        $total = DbalValues::int((clone $qb)->select('COUNT(*)')->executeQuery()->fetchOne());
        $qb->select(...array_map(static fn (string $column): string => 'r.' . $column, self::RECORD_COLUMNS))
            ->orderBy('r.name_key')->addOrderBy('r.record_type')->addOrderBy('r.id')->setFirstResult($page->offset())->setMaxResults($page->perPage);
        $items = [];
        foreach ($qb->executeQuery()->fetchAllAssociative() as $row) {
            $view = ($row['tenant_id'] ?? null) === $tenant->value && ($row['zone_snapshot_id'] ?? null) === $zone->value ? $this->hydrateRecord($row, $zone) : null;
            if ($view instanceof RecordSnapshotView) {
                $items[] = $view;
            }
        }

        return new SnapshotPage($items, $total, $page);
    }

    /**
     * {@inheritDoc}
     */
    public function purgeTombstones(DateTimeImmutable $before, int $limit): int
    {
        $zones = $this->ids(
            $this->connection->createQueryBuilder()->select('id')->from($this->tables->zoneSnapshot())
                ->where('deleted_at IS NOT NULL AND deleted_at < :before')->setParameter('before', DbalValues::instant($before))
                ->orderBy('id')->setMaxResults($limit),
        );
        if ($zones === []) {
            return 0;
        }
        $records = $this->ids(
            $this->connection->createQueryBuilder()->select('id')->from($this->tables->recordSnapshot())
                ->where('zone_snapshot_id IN (:zones)')->setParameter('zones', $zones, ArrayParameterType::STRING)
                ->orderBy('id')->setMaxResults($limit),
        );
        if ($records !== []) {
            return $this->deleteIds($this->tables->recordSnapshot(), $records);
        }

        return $this->deleteIds($this->tables->zoneSnapshot(), $zones);
    }

    /**
     * The ids a query selects.
     *
     * @return list<string>
     */
    private function ids(QueryBuilder $qb): array
    {
        $ids = [];
        foreach ($qb->executeQuery()->fetchFirstColumn() as $id) {
            if (is_string($id)) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * Deletes rows by id.
     *
     * @param list<string> $ids
     */
    private function deleteIds(string $table, array $ids): int
    {
        if ($ids === []) {
            return 0;
        }

        return (int) $this->connection->executeStatement('DELETE FROM ' . $table . ' WHERE id IN (?)', [$ids], [ArrayParameterType::STRING]);
    }

    /**
     * The state row of the connection (re-checked), optionally locked.
     *
     * @return array<string, mixed>|null
     */
    private function stateRow(TenantRef $tenant, ConnectionId $connection, bool $lock): ?array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT ' . implode(', ', self::STATE_COLUMNS) . ', lease_holder FROM ' . $this->tables->refreshState() . ' WHERE connection_id = ? AND tenant_id = ?' . ($lock ? $this->forUpdate() : ''),
            [$connection->value, $tenant->value],
        );

        return $row !== false && ($row['tenant_id'] ?? null) === $tenant->value && ($row['connection_id'] ?? null) === $connection->value ? $row : null;
    }

    /**
     * The zone row of the connection (re-checked), optionally locked.
     *
     * @return array<string, mixed>|null
     */
    private function zoneRow(TenantRef $tenant, ConnectionId $connection, ProviderZoneId $zone, bool $lock): ?array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT id, tenant_id, connection_id, provider_zone_id, ' . implode(', ', self::ZONE_DIFF) . ', local_written_at, deleted_at, version FROM ' . $this->tables->zoneSnapshot()
            . ' WHERE connection_id = ? AND provider_zone_id = ? AND tenant_id = ?' . ($lock ? $this->forUpdate() : ''),
            [$connection->value, $zone->value, $tenant->value],
        );

        return $row !== false && ($row['tenant_id'] ?? null) === $tenant->value && ($row['connection_id'] ?? null) === $connection->value && ($row['provider_zone_id'] ?? null) === $zone->value ? $row : null;
    }

    /**
     * The record row of the zone (re-checked, locked).
     *
     * @return array<string, mixed>|null
     */
    private function recordRow(TenantRef $tenant, string $zoneId, ProviderRecordId $record): ?array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT id, tenant_id, zone_snapshot_id, provider_record_id, version FROM ' . $this->tables->recordSnapshot() . ' WHERE zone_snapshot_id = ? AND provider_record_id = ? AND tenant_id = ?' . $this->forUpdate(),
            [$zoneId, $record->value, $tenant->value],
        );

        return $row !== false && ($row['tenant_id'] ?? null) === $tenant->value && ($row['zone_snapshot_id'] ?? null) === $zoneId && ($row['provider_record_id'] ?? null) === $record->value ? $row : null;
    }

    /**
     * How many records the zone row holds.
     */
    private function recordCount(TenantRef $tenant, string $zoneId): int
    {
        return DbalValues::int($this->connection->fetchOne('SELECT COUNT(*) FROM ' . $this->tables->recordSnapshot() . ' WHERE tenant_id = ? AND zone_snapshot_id = ?', [$tenant->value, $zoneId]));
    }

    /**
     * Marks a zone written locally (its records changed) and stores its record count.
     */
    private function touchZone(TenantRef $tenant, string $zoneId, DateTimeImmutable $now): void
    {
        $this->connection->executeStatement(
            'UPDATE ' . $this->tables->zoneSnapshot() . ' SET local_written_at = ?, record_count = ?, version = version + 1 WHERE id = ? AND tenant_id = ?',
            [DbalValues::instant($now), $this->recordCount($tenant, $zoneId), $zoneId, $tenant->value],
        );
    }

    /**
     * Whether a local write at or after the fetch start holds the row.
     *
     * @param array<string, mixed> $row
     */
    private function writtenSince(array $row, DateTimeImmutable $fetchStartedAt): bool
    {
        $written = DbalValues::readInstant($row['local_written_at'] ?? null);

        return $written instanceof DateTimeImmutable && DbalValues::instant($written) >= DbalValues::instant($fetchStartedAt);
    }

    /**
     * Whether a stored row differs from new values on the given columns (booleans, numbers and JSON normalised).
     *
     * @param array<string, mixed> $row
     * @param array<string, bool|int|string|null> $values
     * @param list<string> $columns
     */
    private function differs(array $row, array $values, array $columns): bool
    {
        foreach ($columns as $column) {
            if ($this->normalise($row[$column] ?? null, $values[$column] ?? null) !== $this->normalise($values[$column] ?? null, $values[$column] ?? null)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A comparable form of a column value, shaped by the new value's type.
     */
    private function normalise(mixed $value, bool|int|string|null $like): string
    {
        if ($value === null) {
            return "\0null";
        }
        if (is_bool($like)) {
            return in_array($value, [true, 1, '1', 't', 'true'], true) ? '1' : '0';
        }
        if (is_int($like)) {
            return (string) DbalValues::int($value);
        }
        if (is_string($value) && is_string($like) && ($like === '' || $like[0] === '[' || $like[0] === '{')) {
            return DbalValues::json(self::canonical(DbalValues::readJson($value)));
        }
        $text = is_string($value) ? $value : (is_int($value) ? (string) $value : '');

        return DbalValues::readInstant($text) instanceof DateTimeImmutable ? DbalValues::instant(DbalValues::readInstant($text)) ?? $text : $text;
    }

    /**
     * A decoded JSON value with the keys of every object sorted (lists keep their order), so a database that stores
     * JSON with its own key order (MySQL) compares equal to the text the kit wrote.
     *
     * @param array<array-key, mixed> $value
     *
     * @return array<array-key, mixed>
     */
    private static function canonical(array $value): array
    {
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = self::canonical($item);
            }
        }
        if (!array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }

    /**
     * Updates a row by id; a change bumps its version.
     *
     * @param array<string, bool|int|string|null> $values
     * @param array<string, ParameterType> $types
     */
    private function updateRow(string $table, array $values, string $id, bool $bump, array $types): void
    {
        $sets   = [];
        $params = [];
        $kinds  = [];
        foreach ($values as $column => $value) {
            $sets[]   = $column . ' = ?';
            $params[] = $value;
            $kinds[]  = $types[$column] ?? (is_int($value) ? ParameterType::INTEGER : ParameterType::STRING);
        }
        $params[] = $id;
        $kinds[]  = ParameterType::STRING;
        $this->connection->executeStatement('UPDATE ' . $table . ' SET ' . implode(', ', $sets) . ($bump ? ', version = version + 1' : '') . ' WHERE id = ?', $params, $kinds);
    }

    /**
     * Inserts a row under a savepoint; false when the unique key already exists (nothing inserted, the caller's
     * transaction intact).
     *
     * @param array<string, bool|int|string|null> $row
     * @param array<string, ParameterType> $types
     */
    private function insertOrIgnore(string $table, array $row, array $types = []): bool
    {
        $this->connection->createSavepoint('nowo_dns_kit_snapshot');

        try {
            $this->connection->insert($table, $row, $types);
            $this->connection->releaseSavepoint('nowo_dns_kit_snapshot');

            return true;
        } catch (UniqueConstraintViolationException) {
            $this->connection->rollbackSavepoint('nowo_dns_kit_snapshot');

            return false;
        }
    }

    /**
     * The stored values of a zone (without the enrichments).
     *
     * @return array<string, bool|int|string|null>
     */
    private function zoneValues(Zone $zone): array
    {
        return [
            'provider_zone_id'      => $zone->id->value,
            'name'                  => $zone->name->value,
            'name_key'              => strtolower($zone->name->value),
            'status'                => $zone->status->value,
            'paused'                => $zone->paused,
            'zone_type'             => $zone->type->value,
            'plan_name'             => $this->text($zone->planName, self::TEXT),
            'name_servers'          => DbalValues::json(array_values($zone->nameServers)),
            'original_name_servers' => DbalValues::json(array_values($zone->originalNameServers)),
            'original_registrar'    => $this->text($zone->originalRegistrar, self::TEXT),
            'account_id'            => $zone->accountId->value,
            'account_name'          => $this->text($zone->accountName, self::TEXT),
            'provider_created_on'   => DbalValues::instant($zone->createdOn),
            'provider_modified_on'  => DbalValues::instant($zone->modifiedOn),
            'activated_on'          => DbalValues::instant($zone->activatedOn),
        ];
    }

    /**
     * The stored values of a record.
     *
     * @return array<string, bool|int|string|null>
     */
    private function recordValues(DnsRecord $record): array
    {
        return [
            'record_type'          => $record->type->value,
            'name'                 => $record->name->value,
            'name_key'             => strtolower($record->name->value),
            'content'              => $record->content->value,
            'ttl'                  => $record->ttl->seconds,
            'proxied'              => $record->proxied,
            'proxiable'            => $record->proxiable,
            'priority'             => $record->priority?->value,
            'comment'              => $this->text($record->comment, self::COMMENT),
            'provider_modified_on' => DbalValues::instant($record->modifiedOn),
        ];
    }

    /**
     * The parameter types of a record row (booleans and integers).
     *
     * @return array<string, ParameterType>
     */
    private function recordTypes(): array
    {
        return ['proxied' => ParameterType::BOOLEAN, 'proxiable' => ParameterType::BOOLEAN, 'ttl' => ParameterType::INTEGER, 'priority' => ParameterType::INTEGER, 'seen_generation' => ParameterType::INTEGER, 'version' => ParameterType::INTEGER];
    }

    /**
     * A free text cut to its column.
     */
    private function text(?string $value, int $length): ?string
    {
        return $value === null ? null : mb_substr($value, 0, $length, 'UTF-8');
    }

    /**
     * A LIKE pattern part with `!`, `%` and `_` escaped (`ESCAPE '!'`).
     */
    private function like(string $text): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $text);
    }

    /**
     * The row-lock suffix (SQLite locks the whole database on write and has no `FOR UPDATE`).
     */
    private function forUpdate(): string
    {
        return $this->connection->getDatabasePlatform() instanceof SQLitePlatform ? '' : ' FOR UPDATE';
    }

    /**
     * The id of a row read by key.
     *
     * @param array<string, mixed> $row
     */
    private function id(array $row): string
    {
        return DbalValues::string($row['id'] ?? null) ?? '';
    }

    /**
     * A boolean column (drivers return bool, int or string).
     */
    private function bool(mixed $value): bool
    {
        return in_array($value, [true, 1, '1', 't', 'true'], true);
    }

    /**
     * A zone view from a row, or null for a row the kit did not write.
     *
     * @param array<string, mixed> $row
     */
    private function hydrateZone(array $row): ?ZoneSnapshotView
    {
        $id         = DbalValues::string($row['id'] ?? null) ?? '';
        $connection = DbalValues::string($row['connection_id'] ?? null) ?? '';
        $zoneId     = DbalValues::string($row['provider_zone_id'] ?? null) ?? '';
        $name       = ZoneName::toAscii(DbalValues::string($row['name'] ?? null) ?? '');
        if (!ConnectionId::isValid($id) || !ConnectionId::isValid($connection) || preg_match(ProviderZoneId::PATTERN, $zoneId) !== 1 || $name === null) {
            return null;
        }
        $gaps     = [];
        $warnings = [];
        foreach (DbalValues::readJson($row['gaps'] ?? null) as $key => $gap) {
            if ($key === self::WARNINGS_KEY) {
                $warnings = SnapshotWarning::listFromArray($gap);

                continue;
            }
            $known = is_string($gap) ? EnrichmentGap::tryFrom($gap) : null;
            if ($known !== null) {
                $gaps[(string) $key] = $known;
            }
        }
        $ssl = DbalValues::string($row['ssl_mode'] ?? null);

        return new ZoneSnapshotView(
            new ZoneSnapshotId($id),
            new ConnectionId($connection),
            new ProviderZoneId($zoneId),
            new ZoneName($name),
            ZoneStatus::tryFrom(DbalValues::string($row['status'] ?? null) ?? '') ?? ZoneStatus::Unknown,
            $this->bool($row['paused'] ?? null),
            ZoneType::tryFrom(DbalValues::string($row['zone_type'] ?? null) ?? '') ?? ZoneType::Unknown,
            DbalValues::string($row['plan_name'] ?? null),
            $this->strings($row['name_servers'] ?? null),
            $this->strings($row['original_name_servers'] ?? null),
            DbalValues::string($row['original_registrar'] ?? null),
            DbalValues::string($row['account_id'] ?? null) ?? '',
            DbalValues::string($row['account_name'] ?? null),
            $ssl !== null ? SslMode::tryFrom($ssl) ?? SslMode::Unknown : null,
            DbalValues::readInstant($row['registrar_expires_on'] ?? null),
            $gaps,
            DbalValues::int($row['record_count'] ?? null),
            DbalValues::readInstant($row['provider_created_on'] ?? null),
            DbalValues::readInstant($row['provider_modified_on'] ?? null),
            DbalValues::readInstant($row['activated_on'] ?? null),
            DbalValues::readInstant($row['deleted_at'] ?? null),
            DbalValues::int($row['version'] ?? null),
            $warnings,
        );
    }

    /**
     * A stored or new `gaps` JSON without its warnings (0.3.2, ZMY-I3): a change only in skipped-object counts is not
     * a zone change (no version bump, counted `same`); the row is still written, so the warnings stay current. A
     * missing or unreadable value reads as no gaps.
     */
    private function gapsWithoutWarnings(mixed $gaps): string
    {
        return DbalValues::json(array_diff_key(DbalValues::readJson($gaps), [self::WARNINGS_KEY => true]));
    }

    /**
     * The `gaps` column of a zone: its enrichment gaps, plus (0.3.1) its warnings under {@see self::WARNINGS_KEY}
     * (a key no gap uses; readers before 0.3.1 skip it, as it is not a gap string). No schema change.
     *
     * @return array<string, mixed>
     */
    private function gapsJson(ZoneDetails $details): array
    {
        $json = array_map(static fn (EnrichmentGap $gap): string => $gap->value, $details->gaps);
        if ($details->warnings !== []) {
            $json[self::WARNINGS_KEY] = array_map(static fn (SnapshotWarning $warning): array => $warning->toArray(), $details->warnings);
        }

        return $json;
    }

    /**
     * A record view from a row, or null for a row the kit did not write.
     *
     * @param array<string, mixed> $row
     */
    private function hydrateRecord(array $row, ZoneSnapshotId $zone): ?RecordSnapshotView
    {
        $type     = RecordType::tryFrom(DbalValues::string($row['record_type'] ?? null) ?? '');
        $recordId = DbalValues::string($row['provider_record_id'] ?? null) ?? '';
        if ($type === null || preg_match(ProviderRecordId::PATTERN, $recordId) !== 1) {
            return null;
        }
        $priority = $row['priority'] ?? null;

        return new RecordSnapshotView(
            DbalValues::string($row['id'] ?? null) ?? '',
            $zone,
            new ProviderRecordId($recordId),
            $type,
            DbalValues::string($row['name'] ?? null) ?? '',
            DbalValues::string($row['content'] ?? null) ?? '',
            DbalValues::int($row['ttl'] ?? null),
            ($row['proxied'] ?? null) === null ? null : $this->bool($row['proxied']),
            $this->bool($row['proxiable'] ?? null),
            $priority === null ? null : DbalValues::int($priority),
            DbalValues::string($row['comment'] ?? null),
            DbalValues::readInstant($row['provider_modified_on'] ?? null),
            DbalValues::int($row['version'] ?? null),
        );
    }

    /**
     * A state view from a row.
     *
     * @param array<string, mixed> $row
     */
    private function hydrateState(array $row): RefreshStateView
    {
        $detail = [];
        foreach (DbalValues::readJson($row['last_error_detail'] ?? null) as $key => $value) {
            if (is_int($value) || is_string($value) || $value === null) {
                $detail[(string) $key] = $value;
            } elseif (is_array($value)) {
                $detail[(string) $key] = array_values(array_map(DbalValues::int(...), $value));
            }
        }

        return new RefreshStateView(
            new ConnectionId(DbalValues::string($row['connection_id'] ?? null) ?? ''),
            RefreshStatus::tryFrom(DbalValues::string($row['status'] ?? null) ?? '') ?? RefreshStatus::Idle,
            DbalValues::int($row['generation'] ?? null),
            DbalValues::readInstant($row['lease_until'] ?? null),
            DbalValues::readInstant($row['last_attempt_at'] ?? null),
            DbalValues::readInstant($row['last_success_at'] ?? null),
            DbalValues::string($row['last_error_code'] ?? null),
            DbalValues::readInstant($row['last_error_at'] ?? null),
            $detail,
            DbalValues::readInstant($row['requested_at'] ?? null),
            DbalValues::int($row['zone_count'] ?? null),
            DbalValues::int($row['record_count'] ?? null),
            DbalValues::int($row['version'] ?? null),
        );
    }

    /**
     * A JSON list of strings.
     *
     * @return list<string>
     */
    private function strings(mixed $value): array
    {
        $list = [];
        foreach (DbalValues::readJson($value) as $item) {
            if (is_string($item)) {
                $list[] = $item;
            }
        }

        return $list;
    }
}
