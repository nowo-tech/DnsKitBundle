<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Port;

use DateTimeImmutable;
use Nowo\DnsKitBundle\Domain\Model\WriteLogEntry;
use Nowo\DnsKitBundle\Domain\Value\IdempotencyKey;
use Nowo\DnsKitBundle\Domain\Value\TenantRef;

/**
 * The write log (table `<prefix>dns_write_log`, Q-DNS-11): one row per provider write and the idempotency store,
 * unique `(tenant_id, idempotency_key)`. Writes run inside the caller's write unit.
 */
interface DnsWriteLogInterface
{
    /**
     * Reserves the entry's idempotency key (outcome pending). Returns null when this call holds the key, or the row
     * already holding it. A pending row older than `$staleBefore` is taken over (its call died); the takeover is a
     * conditional update, so only one caller wins.
     */
    public function reserve(WriteLogEntry $entry, DateTimeImmutable $staleBefore): ?WriteLogEntry;

    /**
     * Writes the final state of a reserved entry (matched by tenant, id and the pending outcome).
     *
     * @return bool false when the reservation is no longer this entry's (taken over by another request, ZFN-L1)
     */
    public function finish(WriteLogEntry $entry): bool;

    /**
     * Removes a reserved entry (a transient failure: the key may be used again).
     *
     * @return bool false when the reservation is no longer this entry's
     */
    public function release(WriteLogEntry $entry): bool;

    /**
     * Appends an entry without a key.
     */
    public function append(WriteLogEntry $entry): void;

    /**
     * The entry holding the key in the tenant, or null.
     */
    public function findByKey(TenantRef $tenant, IdempotencyKey $key): ?WriteLogEntry;
}
