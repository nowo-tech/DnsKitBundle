<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Value;

/**
 * What an access check is about, for per-object rules: a connection, optionally one of its zones and records
 * (provider ids in 0.1.0; snapshot ids from 0.2.0).
 */
final readonly class DnsSubjectRef
{
    /**
     * Names the subject.
     */
    public function __construct(
        public ConnectionId $connection,
        public ?ProviderZoneId $zone = null,
        public ?ProviderRecordId $record = null,
    ) {
    }
}
