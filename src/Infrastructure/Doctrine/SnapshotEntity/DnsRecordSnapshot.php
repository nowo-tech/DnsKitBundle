<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Infrastructure\Doctrine\SnapshotEntity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Nowo\DnsKitBundle\Infrastructure\Dbal\DbalSnapshotStore;

/**
 * Read-only mapping of `<prefix>dns_record_snapshot` (contract section 6.2, 0.2.0): one row per provider record of a
 * zone snapshot, written through DBAL only ({@see DbalSnapshotStore}); XML twin in
 * `Resources/config/doctrine-snapshot`. Mapped only with `snapshot.enabled: true`. TXT content is public DNS data and
 * is stored in clear; events and audit carry its fingerprint only.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'dns_record_snapshot')]
#[ORM\UniqueConstraint(name: 'dns_record_snapshot_zone_record', columns: ['zone_snapshot_id', 'provider_record_id'])]
#[ORM\Index(name: 'dns_record_snapshot_lookup', columns: ['tenant_id', 'zone_snapshot_id', 'record_type', 'name_key'])]
#[ORM\Index(name: 'dns_record_snapshot_connection', columns: ['connection_id'])]
class DnsRecordSnapshot
{
    /**
     * Mapping only; rows come from DBAL.
     */
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(name: 'id', type: 'string', length: 36)]
        public readonly string $id,
        #[ORM\Column(name: 'tenant_id', type: 'string', length: 128)]
        public readonly string $tenantId,
        #[ORM\Column(name: 'connection_id', type: 'string', length: 36)]
        public readonly string $connectionId,
        #[ORM\Column(name: 'zone_snapshot_id', type: 'string', length: 36)]
        public readonly string $zoneSnapshotId,
        #[ORM\Column(name: 'provider_record_id', type: 'string', length: 64)]
        public readonly string $providerRecordId,
        #[ORM\Column(name: 'record_type', type: 'string', length: 8)]
        public readonly string $recordType,
        #[ORM\Column(name: 'name', type: 'string', length: 253)]
        public readonly string $name,
        #[ORM\Column(name: 'name_key', type: 'string', length: 253)]
        public readonly string $nameKey,
        #[ORM\Column(name: 'content', type: 'text')]
        public readonly string $content,
        #[ORM\Column(name: 'ttl', type: 'integer')]
        public readonly int $ttl,
        #[ORM\Column(name: 'proxied', type: 'boolean', nullable: true)]
        public readonly ?bool $proxied,
        #[ORM\Column(name: 'proxiable', type: 'boolean')]
        public readonly bool $proxiable,
        #[ORM\Column(name: 'priority', type: 'integer', nullable: true)]
        public readonly ?int $priority,
        #[ORM\Column(name: 'comment', type: 'string', length: 100, nullable: true)]
        public readonly ?string $comment,
        #[ORM\Column(name: 'provider_modified_on', type: 'datetime_immutable', nullable: true)]
        public readonly ?DateTimeImmutable $providerModifiedOn,
        #[ORM\Column(name: 'local_written_at', type: 'datetime_immutable', nullable: true)]
        public readonly ?DateTimeImmutable $localWrittenAt,
        #[ORM\Column(name: 'seen_generation', type: 'bigint')]
        public readonly int $seenGeneration,
        #[ORM\Column(name: 'version', type: 'integer')]
        public readonly int $version,
    ) {
    }
}
