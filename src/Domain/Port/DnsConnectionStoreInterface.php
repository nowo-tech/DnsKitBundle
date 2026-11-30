<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Port;

use DateTimeImmutable;
use Nowo\DnsKitBundle\Domain\Dto\TokenCheck;
use Nowo\DnsKitBundle\Domain\Enum\ConnectionStatus;
use Nowo\DnsKitBundle\Domain\Enum\DnsScope;
use Nowo\DnsKitBundle\Domain\Exception\DnsLimitExceededException;
use Nowo\DnsKitBundle\Domain\Exception\DnsValidationException;
use Nowo\DnsKitBundle\Domain\Model\ConnectionRecord;
use Nowo\DnsKitBundle\Domain\Value\ConnectionId;
use Nowo\DnsKitBundle\Domain\Value\TenantRef;

/**
 * The connections (table `<prefix>dns_connection`). Every lookup is `(tenant_id, id)` with a byte-exact re-check
 * (REQ-SEC-006): a foreign id is not found. Writes run inside the caller's write unit
 * ({@see DnsWriteRunnerInterface}).
 */
interface DnsConnectionStoreInterface
{
    /**
     * The tenant's connection, or null (missing or foreign).
     */
    public function find(TenantRef $tenant, ConnectionId $id): ?ConnectionRecord;

    /**
     * The tenant's connections, by label key.
     *
     * @return list<ConnectionRecord>
     */
    public function listByTenant(TenantRef $tenant): array;

    /**
     * How many connections the tenant holds.
     */
    public function count(TenantRef $tenant): int;

    /**
     * Inserts a connection into a free per-tenant slot (1..`$maxPerTenant`), so the cap holds under concurrent adds
     * on every platform.
     *
     * @throws DnsValidationException `label_duplicate` when the tenant already has the label
     * @throws DnsLimitExceededException when every slot is taken
     */
    public function insert(ConnectionRecord $record, int $maxPerTenant): void;

    /**
     * Writes a changed connection when the stored version is `$expectedVersion` (label, token and check fields).
     *
     * @throws DnsValidationException `label_duplicate`
     *
     * @return bool false when the row is missing or its version differs
     */
    public function update(ConnectionRecord $record, int $expectedVersion): bool;

    /**
     * Applies a re-check result when it is newer than the stored one and bumps the version (ZFN-L2: an edit read
     * before it is then stale instead of writing the old status back). An Invalid status marks the connection invalid.
     */
    public function applyCheck(TenantRef $tenant, ConnectionId $id, TokenCheck $check, DateTimeImmutable $now): bool;

    /**
     * Marks a connection invalid (a token that no longer opens or authenticates) and bumps the version.
     */
    public function markInvalid(TenantRef $tenant, ConnectionId $id, DateTimeImmutable $now): void;

    /**
     * Flips one scope to Missing after the provider refused a write for it (Q-DNS-7) and bumps the version.
     */
    public function markScopeMissing(TenantRef $tenant, ConnectionId $id, DnsScope $scope, DateTimeImmutable $now): void;

    /**
     * Deletes the connection when its version is `$expectedVersion`.
     *
     * @return bool false when the row is missing or its version differs
     */
    public function delete(TenantRef $tenant, ConnectionId $id, int $expectedVersion): bool;

    /**
     * Locks the connection row (`SELECT … FOR UPDATE`) for the rest of the unit: the per-connection lock of a write's
     * bookkeeping. Null when it no longer exists.
     */
    public function lock(TenantRef $tenant, ConnectionId $id): ?ConnectionStatus;

    /**
     * Connections whose token is sealed under another key than `$currentKeyId`, after `$afterId` (keyset paging by
     * id, every tenant), for the rotation command.
     *
     * @return list<ConnectionRecord>
     */
    public function sealedWithOtherKey(string $currentKeyId, ?string $afterId, int $limit): array;
}
