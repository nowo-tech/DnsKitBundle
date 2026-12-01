<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Value;

/**
 * What an access check is about, for per-object rules: a connection, optionally one of its zones and records
 * by their provider ids (the same ids in live calls and snapshot reads; never snapshot row ids).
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
