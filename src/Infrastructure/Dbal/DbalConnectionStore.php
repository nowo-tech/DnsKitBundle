<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Infrastructure\Dbal;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Nowo\DnsKitBundle\Domain\Dto\ProviderAccount;
use Nowo\DnsKitBundle\Domain\Dto\TokenCheck;
use Nowo\DnsKitBundle\Domain\Enum\ConnectionStatus;
use Nowo\DnsKitBundle\Domain\Enum\DnsScope;
use Nowo\DnsKitBundle\Domain\Enum\ScopeState;
use Nowo\DnsKitBundle\Domain\Enum\TokenStatus;
use Nowo\DnsKitBundle\Domain\Exception\DnsKitException;
use Nowo\DnsKitBundle\Domain\Exception\DnsLimitExceededException;
use Nowo\DnsKitBundle\Domain\Exception\DnsValidationException;
use Nowo\DnsKitBundle\Domain\Model\ConnectionRecord;
use Nowo\DnsKitBundle\Domain\Port\DnsConnectionStoreInterface;
use Nowo\DnsKitBundle\Domain\Value\ActorRef;
use Nowo\DnsKitBundle\Domain\Value\ConnectionId;
use Nowo\DnsKitBundle\Domain\Value\ConnectionLabel;
use Nowo\DnsKitBundle\Domain\Value\ProviderAccountId;
use Nowo\DnsKitBundle\Domain\Value\ProviderKey;
use Nowo\DnsKitBundle\Domain\Value\SealedSecret;
use Nowo\DnsKitBundle\Domain\Value\TenantRef;

use function array_map;
use function explode;
use function in_array;
use function is_array;
use function is_string;

/**
 * {@see DnsConnectionStoreInterface} on DBAL (table `<prefix>dns_connection`). Bound parameters only; every row read
 * by key is re-checked byte for byte in PHP (REQ-SEC-006), on top of the binary NO PAD collations of MySQL /
 * MariaDB. The per-tenant cap uses a `slot` column with a unique `(tenant_id, slot)` key: two concurrent adds cannot
 * both take the last slot on any platform (REQ-RUNTIME-003 rule 4). Each insert attempt runs under a savepoint, so a
 * unique violation never aborts the caller's transaction (PostgreSQL). Every change of the status, the scopes or the
 * check result bumps `version` (ZFN-L2), so a relabel or a re-seal read before it cannot write the old values back.
 * Stateless.
 */
final readonly class DbalConnectionStore implements DnsConnectionStoreInterface
{
    /** The columns read into a record. */
    private const COLUMNS = 'id, tenant_id, provider, label, label_key, slot, token_sealed, token_key_id, token_last4, provider_token_id, token_status, token_expires_on, scopes, accounts, checked_at, status, created_by, created_at, updated_by, updated_at, version';

    /**
     * Wires the connection.
     */
    public function __construct(private Connection $connection, private TableNames $tables)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function find(TenantRef $tenant, ConnectionId $id): ?ConnectionRecord
    {
        $row = $this->connection->fetchAssociative('SELECT ' . self::COLUMNS . ' FROM ' . $this->tables->connection() . ' WHERE tenant_id = ? AND id = ?', [$tenant->value, $id->value]);
        if ($row === false || ($row['tenant_id'] ?? null) !== $tenant->value || ($row['id'] ?? null) !== $id->value) {
            return null;
        }

        return $this->hydrate($row);
    }

    /**
     * {@inheritDoc}
     */
    public function listByTenant(TenantRef $tenant): array
    {
        $rows    = $this->connection->fetchAllAssociative('SELECT ' . self::COLUMNS . ' FROM ' . $this->tables->connection() . ' WHERE tenant_id = ? ORDER BY label_key, id', [$tenant->value]);
        $records = [];
        foreach ($rows as $row) {
            if (($row['tenant_id'] ?? null) === $tenant->value) {
                $records[] = $this->hydrate($row);
            }
        }

        return $records;
    }

    /**
     * {@inheritDoc}
     */
    public function count(TenantRef $tenant): int
    {
        $count = 0;
        foreach ($this->connection->fetchFirstColumn('SELECT tenant_id FROM ' . $this->tables->connection() . ' WHERE tenant_id = ?', [$tenant->value]) as $value) {
            $count += $value === $tenant->value ? 1 : 0;
        }

        return $count;
    }

    /**
     * {@inheritDoc}
     */
    public function insert(ConnectionRecord $record, int $maxPerTenant): void
    {
        for ($slot = 1; $slot <= $maxPerTenant; ++$slot) {
            if (in_array($slot, $this->usedSlots($record->tenant), true)) {
                continue;
            }
            $this->connection->createSavepoint('nowo_dns_kit_insert');

            try {
                $this->connection->insert($this->tables->connection(), $this->row($record) + ['slot' => $slot]);
                $this->connection->releaseSavepoint('nowo_dns_kit_insert');

                return;
            } catch (UniqueConstraintViolationException) {
                $this->connection->rollbackSavepoint('nowo_dns_kit_insert');
                if ($this->labelTaken($record->tenant, $record->label->key())) {
                    throw new DnsValidationException('label_duplicate');
                }
            }
        }

        throw new DnsLimitExceededException();
    }

    /**
     * {@inheritDoc}
     */
    public function update(ConnectionRecord $record, int $expectedVersion): bool
    {
        $row = $this->row($record);
        unset($row['id'], $row['tenant_id'], $row['created_by'], $row['created_at']);
        $this->connection->createSavepoint('nowo_dns_kit_update');

        try {
            $count = $this->connection->update($this->tables->connection(), $row, ['id' => $record->id->value, 'tenant_id' => $record->tenant->value, 'version' => $expectedVersion]);
            $this->connection->releaseSavepoint('nowo_dns_kit_update');
        } catch (UniqueConstraintViolationException) {
            $this->connection->rollbackSavepoint('nowo_dns_kit_update');

            throw new DnsValidationException('label_duplicate');
        }

        return $count === 1;
    }

    /**
     * {@inheritDoc}
     */
    public function applyCheck(TenantRef $tenant, ConnectionId $id, TokenCheck $check, DateTimeImmutable $now): bool
    {
        $status = $check->status === TokenStatus::Active ? ConnectionStatus::Active : ConnectionStatus::Invalid;

        return $this->connection->executeStatement(
            'UPDATE ' . $this->tables->connection() . ' SET token_status = ?, provider_token_id = ?, token_expires_on = ?, scopes = ?, accounts = ?, checked_at = ?, status = ?, updated_at = ?, version = version + 1'
            . ' WHERE tenant_id = ? AND id = ? AND status <> ? AND (checked_at IS NULL OR checked_at < ?)',
            [
                $check->status->value, $check->providerTokenId, DbalValues::instant($check->expiresOn), DbalValues::json($this->scopeValues($check->scopes)), DbalValues::json($this->accountValues($check->accounts)),
                DbalValues::instant($check->checkedAt), $status->value, DbalValues::instant($now), $tenant->value, $id->value, ConnectionStatus::Removing->value, DbalValues::instant($check->checkedAt),
            ],
        ) === 1;
    }

    /**
     * {@inheritDoc}
     */
    public function markInvalid(TenantRef $tenant, ConnectionId $id, DateTimeImmutable $now): void
    {
        $this->connection->executeStatement(
            'UPDATE ' . $this->tables->connection() . ' SET status = ?, updated_at = ?, version = version + 1 WHERE tenant_id = ? AND id = ? AND status = ?',
            [ConnectionStatus::Invalid->value, DbalValues::instant($now), $tenant->value, $id->value, ConnectionStatus::Active->value],
        );
    }

    /**
     * {@inheritDoc}
     */
    public function markScopeMissing(TenantRef $tenant, ConnectionId $id, DnsScope $scope, DateTimeImmutable $now): void
    {
        $row = $this->connection->fetchAssociative('SELECT tenant_id, id, scopes FROM ' . $this->tables->connection() . ' WHERE tenant_id = ? AND id = ?' . $this->forUpdate(), [$tenant->value, $id->value]);
        if ($row === false || ($row['tenant_id'] ?? null) !== $tenant->value || ($row['id'] ?? null) !== $id->value) {
            return;
        }
        $scopes                = DbalValues::readJson($row['scopes'] ?? null);
        $scopes[$scope->value] = ScopeState::Missing->value;
        $this->connection->executeStatement('UPDATE ' . $this->tables->connection() . ' SET scopes = ?, updated_at = ?, version = version + 1 WHERE tenant_id = ? AND id = ?', [DbalValues::json($scopes), DbalValues::instant($now), $tenant->value, $id->value]);
    }

    /**
     * {@inheritDoc}
     */
    public function delete(TenantRef $tenant, ConnectionId $id, int $expectedVersion): bool
    {
        return $this->connection->delete($this->tables->connection(), ['tenant_id' => $tenant->value, 'id' => $id->value, 'version' => $expectedVersion]) === 1;
    }

    /**
     * {@inheritDoc}
     */
    public function lock(TenantRef $tenant, ConnectionId $id): ?ConnectionStatus
    {
        $row = $this->connection->fetchAssociative('SELECT tenant_id, id, status FROM ' . $this->tables->connection() . ' WHERE tenant_id = ? AND id = ?' . $this->forUpdate(), [$tenant->value, $id->value]);
        if ($row === false || ($row['tenant_id'] ?? null) !== $tenant->value || ($row['id'] ?? null) !== $id->value) {
            return null;
        }

        return ConnectionStatus::tryFrom(DbalValues::string($row['status'] ?? null) ?? '') ?? ConnectionStatus::Invalid;
    }

    /**
     * {@inheritDoc}
     */
    public function sealedWithOtherKey(string $currentKeyId, ?string $afterId, int $limit): array
    {
        $qb = $this->connection->createQueryBuilder()->select(...array_map('trim', explode(',', self::COLUMNS)))->from($this->tables->connection())
            ->where('token_key_id <> :key')->setParameter('key', $currentKeyId)->orderBy('id')->setMaxResults($limit);
        if ($afterId !== null) {
            $qb->andWhere('id > :after')->setParameter('after', $afterId);
        }
        $records = [];
        foreach ($qb->executeQuery()->fetchAllAssociative() as $row) {
            if (($row['token_key_id'] ?? null) !== $currentKeyId) {
                $records[] = $this->hydrate($row);
            }
        }

        return $records;
    }

    /**
     * The row-lock suffix (SQLite locks the whole database on write and has no `FOR UPDATE`).
     */
    private function forUpdate(): string
    {
        return $this->connection->getDatabasePlatform() instanceof SQLitePlatform ? '' : ' FOR UPDATE';
    }

    /**
     * The slots the tenant holds.
     *
     * @return list<int>
     */
    private function usedSlots(TenantRef $tenant): array
    {
        $slots = [];
        foreach ($this->connection->fetchAllAssociative('SELECT tenant_id, slot FROM ' . $this->tables->connection() . ' WHERE tenant_id = ?', [$tenant->value]) as $row) {
            if (($row['tenant_id'] ?? null) === $tenant->value) {
                $slots[] = DbalValues::int($row['slot'] ?? null);
            }
        }

        return $slots;
    }

    /**
     * Whether the tenant holds the label key.
     */
    private function labelTaken(TenantRef $tenant, string $labelKey): bool
    {
        foreach ($this->connection->fetchAllAssociative('SELECT tenant_id, label_key FROM ' . $this->tables->connection() . ' WHERE tenant_id = ? AND label_key = ?', [$tenant->value, $labelKey]) as $row) {
            if (($row['tenant_id'] ?? null) === $tenant->value && ($row['label_key'] ?? null) === $labelKey) {
                return true;
            }
        }

        return false;
    }

    /**
     * The column values of a record (without the slot).
     *
     * @return array<string, int|string|null>
     */
    private function row(ConnectionRecord $record): array
    {
        return [
            'id'                => $record->id->value,
            'tenant_id'         => $record->tenant->value,
            'provider'          => $record->provider->value,
            'label'             => $record->label->value,
            'label_key'         => $record->label->key(),
            'token_sealed'      => $record->sealedToken->envelope(),
            'token_key_id'      => $record->sealedToken->keyId,
            'token_last4'       => $record->tokenLast4,
            'provider_token_id' => $record->providerTokenId,
            'token_status'      => $record->tokenStatus->value,
            'token_expires_on'  => DbalValues::instant($record->tokenExpiresOn),
            'scopes'            => DbalValues::json($this->scopeValues($record->scopes)),
            'accounts'          => DbalValues::json($this->accountValues($record->accounts)),
            'checked_at'        => DbalValues::instant($record->checkedAt),
            'status'            => $record->status->value,
            'created_by'        => $record->createdBy?->value,
            'created_at'        => DbalValues::instant($record->createdAt),
            'updated_by'        => $record->updatedBy?->value,
            'updated_at'        => DbalValues::instant($record->updatedAt),
            'version'           => $record->version,
        ];
    }

    /**
     * A record from a row.
     *
     * @param array<string, mixed> $row
     *
     * @throws DnsKitException a row the kit did not write
     */
    private function hydrate(array $row): ConnectionRecord
    {
        $scopes = [];
        foreach (DbalValues::readJson($row['scopes'] ?? null) as $scope => $state) {
            $known = DnsScope::tryFrom((string) $scope);
            if ($known !== null && is_string($state)) {
                $scopes[$known->value] = ScopeState::tryFrom($state) ?? ScopeState::Unknown;
            }
        }
        $accounts = [];
        foreach (DbalValues::readJson($row['accounts'] ?? null) as $account) {
            if (is_array($account) && is_string($account['id'] ?? null)) {
                $accounts[] = new ProviderAccount(new ProviderAccountId($account['id']), is_string($account['name'] ?? null) ? $account['name'] : '');
            }
        }
        $createdBy = DbalValues::string($row['created_by'] ?? null);
        $updatedBy = DbalValues::string($row['updated_by'] ?? null);
        $now       = new DateTimeImmutable('@0');

        return new ConnectionRecord(
            new ConnectionId(DbalValues::string($row['id'] ?? null) ?? ''),
            new TenantRef(DbalValues::string($row['tenant_id'] ?? null) ?? ''),
            new ProviderKey(DbalValues::string($row['provider'] ?? null) ?? ''),
            new ConnectionLabel(DbalValues::string($row['label'] ?? null) ?? ''),
            SealedSecret::fromEnvelope(DbalValues::string($row['token_sealed'] ?? null) ?? ''),
            DbalValues::string($row['token_last4'] ?? null) ?? '',
            DbalValues::string($row['provider_token_id'] ?? null),
            TokenStatus::tryFrom(DbalValues::string($row['token_status'] ?? null) ?? '') ?? TokenStatus::Invalid,
            DbalValues::readInstant($row['token_expires_on'] ?? null),
            $scopes,
            $accounts,
            DbalValues::readInstant($row['checked_at'] ?? null),
            ConnectionStatus::tryFrom(DbalValues::string($row['status'] ?? null) ?? '') ?? ConnectionStatus::Invalid,
            $createdBy !== null ? new ActorRef($createdBy) : null,
            DbalValues::readInstant($row['created_at'] ?? null) ?? $now,
            $updatedBy !== null ? new ActorRef($updatedBy) : null,
            DbalValues::readInstant($row['updated_at'] ?? null) ?? $now,
            DbalValues::int($row['version'] ?? null),
        );
    }

    /**
     * The stored form of a scope map.
     *
     * @param array<string, ScopeState> $scopes
     *
     * @return array<string, string>
     */
    private function scopeValues(array $scopes): array
    {
        return array_map(static fn (ScopeState $state): string => $state->value, $scopes);
    }

    /**
     * The stored form of the accounts.
     *
     * @param list<ProviderAccount> $accounts
     *
     * @return list<array{id: string, name: string}>
     */
    private function accountValues(array $accounts): array
    {
        return array_map(static fn (ProviderAccount $account): array => ['id' => $account->id->value, 'name' => $account->name], $accounts);
    }
}
