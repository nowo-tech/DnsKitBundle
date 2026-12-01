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
use Nowo\DnsKitBundle\Domain\Value\TenantRef;

use function count;
use function is_string;

/**
 * {@see DnsDataEraserInterface} on DBAL: ids are selected by key (tenant first, byte-exact re-check through the
 * selected tenant column), then deleted by id, at most `$limit` rows per call (MySQL accepts no `LIMIT` in a `DELETE`
 * subquery). The snapshot tables are only touched when the snapshot is enabled (they may not exist otherwise).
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
        return $this->connection->executeStatement(
            'UPDATE ' . $this->tables->connection() . ' SET status = ?, updated_at = ?, version = version + 1 WHERE tenant_id = ? AND id = ? AND version = ? AND status <> ?',
            [ConnectionStatus::Removing->value, DbalValues::instant($now), $tenant->value, $connection->value, $expectedVersion, ConnectionStatus::Removing->value],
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
        foreach ([$this->tables->recordSnapshot(), $this->tables->zoneSnapshot()] as $table) {
            $deleted = $this->deleteWhere($table, 'id', 'tenant_id = ? AND connection_id = ?', [$tenant->value, $connection->value], $tenant, $limit);
            if ($deleted > 0) {
                return $deleted;
            }
        }

        return $this->deleteWhere($this->tables->refreshState(), 'connection_id', 'tenant_id = ? AND connection_id = ?', [$tenant->value, $connection->value], $tenant, $limit);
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
        $qb = $this->connection->createQueryBuilder()->select('tenant_id', 'id')->from($this->tables->connection())
            ->where('status = :removing')->setParameter('removing', ConnectionStatus::Removing->value)->orderBy('id')->setMaxResults($limit);
        if ($afterId !== null) {
            $qb->andWhere('id > :after')->setParameter('after', $afterId);
        }
        $found = [];
        foreach ($qb->executeQuery()->fetchAllAssociative() as $row) {
            $tenant = DbalValues::string($row['tenant_id'] ?? null);
            $id     = DbalValues::string($row['id'] ?? null);
            if ($tenant !== null && $id !== null && ConnectionId::isValid($id)) {
                $found[] = [new TenantRef($tenant), new ConnectionId($id)];
            }
        }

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
        $ids = [];
        foreach ($this->connection->fetchAllAssociative('SELECT ' . $key . ', tenant_id FROM ' . $table . ' WHERE ' . $where . ' ORDER BY ' . $key, $params) as $row) {
            $id = $row[$key] ?? null;
            if (($row['tenant_id'] ?? null) === $tenant->value && is_string($id)) {
                $ids[] = $id;
                if (count($ids) === $limit) {
                    break;
                }
            }
        }
        if ($ids === []) {
            return 0;
        }

        return (int) $this->connection->executeStatement('DELETE FROM ' . $table . ' WHERE ' . $key . ' IN (?) AND tenant_id = ?', [$ids, $tenant->value], [ArrayParameterType::STRING, ParameterType::STRING]);
    }
}
