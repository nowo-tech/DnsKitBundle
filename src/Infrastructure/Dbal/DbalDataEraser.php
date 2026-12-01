<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Infrastructure\Dbal;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Nowo\DnsKitBundle\Domain\Enum\ConnectionStatus;
use Nowo\DnsKitBundle\Domain\Port\DnsDataEraserInterface;
use Nowo\DnsKitBundle\Domain\Value\ConnectionId;
use Nowo\DnsKitBundle\Domain\Value\SealedSecret;
use Nowo\DnsKitBundle\Domain\Value\TenantRef;

use function count;

/**
 * {@see DnsDataEraserInterface} on DBAL: ids are selected by key with keyset paging (`key > last ORDER BY key LIMIT
 * n`, tenant first, byte-exact re-check of the tenant in PHP), then deleted by id, at most `$limit` rows per call
 * (MySQL accepts no `LIMIT` in a `DELETE` subquery). The snapshot tables are only touched when the snapshot is enabled (they may not exist otherwise).
 * Stateless.
 */
final readonly class DbalDataEraser implements DnsDataEraserInterface
{
    /**
     * @param bool $snapshot whether the snapshot tables exist (`snapshot.enabled`)
     */
    public function __construct(private Connection $connection, private TableNames $tables, private bool $snapshot)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function markRemoving(TenantRef $tenant, ConnectionId $connection, int $expectedVersion, DateTimeImmutable $now): bool
    {
        // The sealed token is blanked in the same statement (ZGB-L3): it never outlives the removal, even when the
        // purge waits for a cron.
        $blank = SealedSecret::removed();

        return $this->connection->executeStatement(
            'UPDATE ' . $this->tables->connection() . ' SET status = ?, token_sealed = ?, token_key_id = ?, updated_at = ?, version = version + 1 WHERE tenant_id = ? AND id = ? AND version = ? AND status <> ?',
            [ConnectionStatus::Removing->value, $blank->envelope(), $blank->keyId, DbalValues::instant($now), $tenant->value, $connection->value, $expectedVersion, ConnectionStatus::Removing->value],
        ) === 1;
    }

    /**
     * {@inheritDoc}
     */
    public function purgeConnectionChunk(TenantRef $tenant, ConnectionId $connection, int $limit): int
    {
        if (!$this->snapshot) {
            return 0;
        }
        // The refresh state first: a run still going on loses its lease at its next unit and writes nothing more.
        foreach ([[$this->tables->refreshState(), 'connection_id'], [$this->tables->recordSnapshot(), 'id'], [$this->tables->zoneSnapshot(), 'id']] as [$table, $key]) {
            $deleted = $this->deleteWhere($table, $key, 'tenant_id = ? AND connection_id = ?', [$tenant->value, $connection->value], $tenant, $limit);
            if ($deleted > 0) {
                return $deleted;
            }
        }

        return 0;
    }

    /**
     * {@inheritDoc}
     */
    public function deleteRemoving(TenantRef $tenant, ConnectionId $connection): bool
    {
        return $this->connection->delete($this->tables->connection(), ['tenant_id' => $tenant->value, 'id' => $connection->value, 'status' => ConnectionStatus::Removing->value]) === 1;
    }

    /**
     * {@inheritDoc}
     */
    public function removing(?string $afterId, int $limit): array
    {
        // Keyset over the raw rows (ZGB-I1): a row skipped as malformed never shortens the page, so a page with fewer
        // than $limit connections means none is left.
        $found = [];
        $after = $afterId;
        do {
            $qb = $this->connection->createQueryBuilder()->select('tenant_id', 'id')->from($this->tables->connection())
                ->where('status = :removing')->setParameter('removing', ConnectionStatus::Removing->value)->orderBy('id')->setMaxResults($limit);
            if ($after !== null) {
                $qb->andWhere('id > :after')->setParameter('after', $after);
            }
            $rows = $qb->executeQuery()->fetchAllAssociative();
            foreach ($rows as $row) {
                $tenant = DbalValues::string($row['tenant_id'] ?? null);
                $id     = DbalValues::string($row['id'] ?? null) ?? '';
                $after  = $id;
                if ($tenant !== null && ConnectionId::isValid($id) && count($found) < $limit) {
                    $found[] = [new TenantRef($tenant), new ConnectionId($id)];
                }
            }
        } while (count($found) < $limit && count($rows) === $limit);

        return $found;
    }

    /**
     * {@inheritDoc}
     */
    public function eraseTenantChunk(TenantRef $tenant, int $limit): int
    {
        $tables = $this->snapshot
            ? [[$this->tables->recordSnapshot(), 'id'], [$this->tables->zoneSnapshot(), 'id'], [$this->tables->refreshState(), 'connection_id']]
            : [];
        $tables[] = [$this->tables->writeLog(), 'id'];
        $tables[] = [$this->tables->connection(), 'id'];
        foreach ($tables as [$table, $key]) {
            $deleted = $this->deleteWhere($table, $key, 'tenant_id = ?', [$tenant->value], $tenant, $limit);
            if ($deleted > 0) {
                return $deleted;
            }
        }

        return 0;
    }

    /**
     * Deletes up to `$limit` rows of the tenant matching the condition (ids selected first, re-checked, then deleted
     * by id). Returns how many.
     *
     * @param list<string> $params
     */
    private function deleteWhere(string $table, string $key, string $where, array $params, TenantRef $tenant, int $limit): int
    {
        // Keyset paging (audit ZFY-F4): at most $limit ids per query, bounded memory, never a full scan into PHP.
        $ids   = [];
        $after = null;
        do {
            $rows = $this->connection->fetchAllAssociative(
                $this->connection->getDatabasePlatform()->modifyLimitQuery('SELECT ' . $key . ', tenant_id FROM ' . $table . ' WHERE ' . $where . ($after !== null ? ' AND ' . $key . ' > ?' : '') . ' ORDER BY ' . $key, $limit),
                $after !== null ? [...$params, $after] : $params,
            );
            foreach ($rows as $row) {
                $id    = DbalValues::string($row[$key] ?? null) ?? '';
                $after = $id;
                if (($row['tenant_id'] ?? null) === $tenant->value && count($ids) < $limit) {
                    $ids[] = $id;
                }
            }
        } while (count($ids) < $limit && count($rows) === $limit);
        if ($ids === []) {
            return 0;
        }

        return (int) $this->connection->executeStatement('DELETE FROM ' . $table . ' WHERE ' . $key . ' IN (?) AND tenant_id = ?', [$ids, $tenant->value], [ArrayParameterType::STRING, ParameterType::STRING]);
    }
}
