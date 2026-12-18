<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Dto;

use DateTimeImmutable;
use Nowo\DnsKitBundle\Domain\Enum\EnrichmentGap;
use Nowo\DnsKitBundle\Domain\Enum\SslMode;
use Nowo\DnsKitBundle\Domain\Enum\ZoneStatus;
use Nowo\DnsKitBundle\Domain\Enum\ZoneType;
use Nowo\DnsKitBundle\Domain\Value\ConnectionId;
use Nowo\DnsKitBundle\Domain\Value\ProviderZoneId;
use Nowo\DnsKitBundle\Domain\Value\ZoneName;
use Nowo\DnsKitBundle\Domain\Value\ZoneSnapshotId;

/**
 * A zone as the snapshot holds it (contract section 6.2): what the last refresh or local write stored, the optional
 * enrichments with their gaps, the record count, the tombstone date of a deleted zone and the row version (the
 * `expectedVersion` of a later write).
 */
final readonly class ZoneSnapshotView
{
    /**
     * @param list<string> $nameServers
     * @param list<string> $originalNameServers
     * @param array<string, EnrichmentGap> $gaps
     * @param list<SnapshotWarning> $warnings what the last refresh of the zone left out (0.3.1): "skipped N records
     *                                        of type X", malformed records, sections unavailable (permission)
     */
    public function __construct(
        public ZoneSnapshotId $id,
        public ConnectionId $connection,
        public ProviderZoneId $providerZoneId,
        public ZoneName $name,
        public ZoneStatus $status,
        public bool $paused,
        public ZoneType $type,
        public ?string $planName,
        public array $nameServers,
        public array $originalNameServers,
        public ?string $originalRegistrar,
        public string $accountId,
        public ?string $accountName,
        public ?SslMode $sslMode,
        public ?DateTimeImmutable $registrarExpiresOn,
        public array $gaps,
        public int $recordCount,
        public ?DateTimeImmutable $providerCreatedOn,
        public ?DateTimeImmutable $providerModifiedOn,
        public ?DateTimeImmutable $activatedOn,
        public ?DateTimeImmutable $deletedAt,
        public int $version,
        public array $warnings = [],
    ) {
    }

    /**
     * Whether the zone is a tombstone (deleted at the provider, kept for `snapshot.tombstone_days`).
     */
    public function isDeleted(): bool
    {
        return $this->deletedAt instanceof DateTimeImmutable;
    }

    /**
     * Whether the registrar expiry falls within the given days of `$now` (false when unknown).
     */
    public function expiresWithin(int $days, DateTimeImmutable $now): bool
    {
        return $this->registrarExpiresOn instanceof DateTimeImmutable && $this->registrarExpiresOn <= $now->modify('+' . $days . ' days');
    }

    /**
     * Whether the SSL mode is a weak one (off or flexible).
     */
    public function hasWeakSsl(): bool
    {
        return $this->sslMode === SslMode::Off || $this->sslMode === SslMode::Flexible;
    }
}
