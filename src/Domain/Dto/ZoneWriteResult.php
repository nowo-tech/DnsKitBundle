<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Dto;

use Nowo\DnsKitBundle\Domain\Enum\DnsAction;
use Nowo\DnsKitBundle\Domain\Value\ProviderZoneId;

/**
 * The outcome of a zone write. `zone` and `nameServers` are null on an idempotent replay (the stored outcome holds
 * ids only); `alreadyExisted` / `alreadyGone` tell an idempotent mapping (contract section 11.2); `snapshotSynced`
 * tells whether the bundle's write unit (in 0.1.0: the write-log row) committed.
 */
final readonly class ZoneWriteResult
{
    /**
     * @param list<string>|null $nameServers
     */
    public function __construct(
        public DnsAction $action,
        public ProviderZoneId $zoneId,
        public ?Zone $zone,
        public ?array $nameServers,
        public bool $alreadyExisted = false,
        public bool $alreadyGone = false,
        public bool $snapshotSynced = true,
        public bool $replayed = false,
    ) {
    }
}
