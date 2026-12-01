<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Infrastructure\Doctrine\SnapshotEntity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Nowo\DnsKitBundle\Infrastructure\Dbal\DbalSnapshotStore;

/**
 * Read-only mapping of `<prefix>dns_zone_snapshot` (contract section 6.2, 0.2.0): one row per provider zone of a
 * connection, written through DBAL only ({@see DbalSnapshotStore}); XML twin in `Resources/config/doctrine-snapshot`.
 * Mapped only with `snapshot.enabled: true`. A deleted zone stays as a tombstone (`deleted_at`) for
 * `snapshot.tombstone_days`.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'dns_zone_snapshot')]
#[ORM\UniqueConstraint(name: 'dns_zone_snapshot_connection_zone', columns: ['connection_id', 'provider_zone_id'])]
#[ORM\Index(name: 'dns_zone_snapshot_tenant_name', columns: ['tenant_id', 'name_key'])]
#[ORM\Index(name: 'dns_zone_snapshot_tenant_status', columns: ['tenant_id', 'status'])]
#[ORM\Index(name: 'dns_zone_snapshot_tenant_expires', columns: ['tenant_id', 'registrar_expires_on'])]
#[ORM\Index(name: 'dns_zone_snapshot_deleted', columns: ['deleted_at'])]
class DnsZoneSnapshot
{
    /**
     * Mapping only; rows come from DBAL.
     *
     * @param array<array-key, mixed> $nameServers
     * @param array<array-key, mixed> $originalNameServers
     * @param array<array-key, mixed> $gaps
     */
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(name: 'id', type: 'string', length: 36)]
        public readonly string $id,
        #[ORM\Column(name: 'tenant_id', type: 'string', length: 128)]
        public readonly string $tenantId,
        #[ORM\Column(name: 'connection_id', type: 'string', length: 36)]
        public readonly string $connectionId,
        #[ORM\Column(name: 'provider_zone_id', type: 'string', length: 64)]
        public readonly string $providerZoneId,
        #[ORM\Column(name: 'name', type: 'string', length: 253)]
        public readonly string $name,
        #[ORM\Column(name: 'name_key', type: 'string', length: 253)]
        public readonly string $nameKey,
        #[ORM\Column(name: 'status', type: 'string', length: 16)]
        public readonly string $status,
        #[ORM\Column(name: 'paused', type: 'boolean')]
        public readonly bool $paused,
        #[ORM\Column(name: 'zone_type', type: 'string', length: 16)]
        public readonly string $zoneType,
        #[ORM\Column(name: 'plan_name', type: 'string', length: 64, nullable: true)]
        public readonly ?string $planName,
        #[ORM\Column(name: 'name_servers', type: 'json')]
        public readonly array $nameServers,
        #[ORM\Column(name: 'original_name_servers', type: 'json')]
        public readonly array $originalNameServers,
        #[ORM\Column(name: 'original_registrar', type: 'string', length: 128, nullable: true)]
        public readonly ?string $originalRegistrar,
        #[ORM\Column(name: 'account_id', type: 'string', length: 64)]
        public readonly string $accountId,
        #[ORM\Column(name: 'account_name', type: 'string', length: 128, nullable: true)]
        public readonly ?string $accountName,
        #[ORM\Column(name: 'ssl_mode', type: 'string', length: 16, nullable: true)]
        public readonly ?string $sslMode,
        #[ORM\Column(name: 'registrar_expires_on', type: 'datetime_immutable', nullable: true)]
        public readonly ?DateTimeImmutable $registrarExpiresOn,
        #[ORM\Column(name: 'gaps', type: 'json')]
        public readonly array $gaps,
        #[ORM\Column(name: 'record_count', type: 'integer')]
        public readonly int $recordCount,
        #[ORM\Column(name: 'provider_created_on', type: 'datetime_immutable', nullable: true)]
        public readonly ?DateTimeImmutable $providerCreatedOn,
        #[ORM\Column(name: 'provider_modified_on', type: 'datetime_immutable', nullable: true)]
        public readonly ?DateTimeImmutable $providerModifiedOn,
        #[ORM\Column(name: 'activated_on', type: 'datetime_immutable', nullable: true)]
        public readonly ?DateTimeImmutable $activatedOn,
        #[ORM\Column(name: 'local_written_at', type: 'datetime_immutable', nullable: true)]
        public readonly ?DateTimeImmutable $localWrittenAt,
        #[ORM\Column(name: 'seen_generation', type: 'bigint')]
        public readonly int $seenGeneration,
        #[ORM\Column(name: 'deleted_at', type: 'datetime_immutable', nullable: true)]
        public readonly ?DateTimeImmutable $deletedAt,
        #[ORM\Column(name: 'version', type: 'integer')]
        public readonly int $version,
    ) {
    }
}
