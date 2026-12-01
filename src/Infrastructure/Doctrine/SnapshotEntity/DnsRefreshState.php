<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Infrastructure\Doctrine\SnapshotEntity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Nowo\DnsKitBundle\Infrastructure\Dbal\DbalSnapshotStore;

/**
 * Read-only mapping of `<prefix>dns_refresh_state` (contract sections 6.2 and 9.2, 0.2.0): one row per connection with
 * the refresh lease, the generation, the last attempt, success and failure (code, time, detail: phase, HTTP status,
 * provider numeric codes; never a body) and the pending request. Written through DBAL only ({@see DbalSnapshotStore});
 * XML twin in `Resources/config/doctrine-snapshot`. Mapped only with `snapshot.enabled: true`.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'dns_refresh_state')]
#[ORM\Index(name: 'dns_refresh_state_tenant', columns: ['tenant_id'])]
#[ORM\Index(name: 'dns_refresh_state_lease', columns: ['status', 'lease_until'])]
class DnsRefreshState
{
    /**
     * Mapping only; rows come from DBAL.
     *
     * @param array<array-key, mixed>|null $lastErrorDetail
     */
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(name: 'connection_id', type: 'string', length: 36)]
        public readonly string $connectionId,
        #[ORM\Column(name: 'tenant_id', type: 'string', length: 128)]
        public readonly string $tenantId,
        #[ORM\Column(name: 'status', type: 'string', length: 16)]
        public readonly string $status,
        #[ORM\Column(name: 'generation', type: 'bigint')]
        public readonly int $generation,
        #[ORM\Column(name: 'lease_until', type: 'datetime_immutable', nullable: true)]
        public readonly ?DateTimeImmutable $leaseUntil,
        #[ORM\Column(name: 'lease_holder', type: 'string', length: 36, nullable: true)]
        public readonly ?string $leaseHolder,
        #[ORM\Column(name: 'last_attempt_at', type: 'datetime_immutable', nullable: true)]
        public readonly ?DateTimeImmutable $lastAttemptAt,
        #[ORM\Column(name: 'last_success_at', type: 'datetime_immutable', nullable: true)]
        public readonly ?DateTimeImmutable $lastSuccessAt,
        #[ORM\Column(name: 'last_error_code', type: 'string', length: 16, nullable: true)]
        public readonly ?string $lastErrorCode,
        #[ORM\Column(name: 'last_error_at', type: 'datetime_immutable', nullable: true)]
        public readonly ?DateTimeImmutable $lastErrorAt,
        #[ORM\Column(name: 'last_error_detail', type: 'json', nullable: true)]
        public readonly ?array $lastErrorDetail,
        #[ORM\Column(name: 'requested_at', type: 'datetime_immutable', nullable: true)]
        public readonly ?DateTimeImmutable $requestedAt,
        #[ORM\Column(name: 'zone_count', type: 'integer')]
        public readonly int $zoneCount,
        #[ORM\Column(name: 'record_count', type: 'integer')]
        public readonly int $recordCount,
        #[ORM\Column(name: 'version', type: 'integer')]
        public readonly int $version,
    ) {
    }
}
