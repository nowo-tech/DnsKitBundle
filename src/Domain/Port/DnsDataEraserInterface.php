<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Port;

use DateTimeImmutable;
use Nowo\DnsKitBundle\Domain\Value\ConnectionId;
use Nowo\DnsKitBundle\Domain\Value\SealedSecret;
use Nowo\DnsKitBundle\Domain\Value\TenantRef;

/**
 * Chunked deletes across the kit's tables (contract sections 9.3 and 10): the removal of a connection with its
 * snapshot (resumable by `nowo:dns-kit:connection:purge`) and the erasure of a tenant (`nowo:dns-kit:tenant:erase`).
 * Every method runs inside the caller's write unit and deletes at most `$limit` rows, so no unit holds long locks.
 */
interface DnsDataEraserInterface
{
    /**
     * Marks the tenant's connection `removing` when its version is `$expectedVersion` (version + 1) and blanks its
     * sealed token in the same statement ({@see SealedSecret::removed()}): it is
     * then "not found" for every service, its refresh stops and its token is gone before the purge runs.
     */
    public function markRemoving(TenantRef $tenant, ConnectionId $connection, int $expectedVersion, DateTimeImmutable $now): bool;

    /**
     * Deletes up to `$limit` snapshot rows of a removing connection (records, then zones, then its refresh state).
     * Returns how many (0 when none is left).
     */
    public function purgeConnectionChunk(TenantRef $tenant, ConnectionId $connection, int $limit): int;

    /**
     * Deletes the removing connection row itself (its write log is kept: ids and codes only).
     */
    public function deleteRemoving(TenantRef $tenant, ConnectionId $connection): bool;

    /**
     * Connections of every tenant left in `removing`, by id after `$afterId`. Fewer than `$limit` only when none is
     * left (a malformed row is skipped, never counted as the end).
     *
     * @return list<array{0: TenantRef, 1: ConnectionId}>
     */
    public function removing(?string $afterId, int $limit): array;

    /**
     * Deletes up to `$limit` rows of the tenant: snapshot records, zones, refresh states, write log, then
     * connections. Returns how many (0 when nothing of the tenant is left).
     */
    public function eraseTenantChunk(TenantRef $tenant, int $limit): int;
}
