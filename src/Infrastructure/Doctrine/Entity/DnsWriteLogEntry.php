<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Infrastructure\Doctrine\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Nowo\DnsKitBundle\Infrastructure\Dbal\DbalWriteLog;

/**
 * Read-only mapping of `<prefix>dns_write_log` (contract section 6.2, Q-DNS-11, plus `request_hash` and `flag`).
 * Written through DBAL only ({@see DbalWriteLog}); XML twin in `Resources/config/doctrine`. Ids, codes and
 * outcomes only: never a record value or a token.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'dns_write_log')]
#[ORM\UniqueConstraint(name: 'dns_write_log_tenant_key', columns: ['tenant_id', 'idempotency_key'])]
#[ORM\Index(name: 'dns_write_log_connection_time', columns: ['connection_id', 'occurred_at'])]
class DnsWriteLogEntry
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
        #[ORM\Column(name: 'action', type: 'string', length: 32)]
        public readonly string $action,
        #[ORM\Column(name: 'provider_zone_id', type: 'string', length: 64, nullable: true)]
        public readonly ?string $providerZoneId,
        #[ORM\Column(name: 'provider_record_id', type: 'string', length: 64, nullable: true)]
        public readonly ?string $providerRecordId,
        #[ORM\Column(name: 'record_type', type: 'string', length: 8, nullable: true)]
        public readonly ?string $recordType,
        #[ORM\Column(name: 'idempotency_key', type: 'string', length: 64, nullable: true)]
        public readonly ?string $idempotencyKey,
        #[ORM\Column(name: 'request_hash', type: 'string', length: 64, nullable: true)]
        public readonly ?string $requestHash,
        #[ORM\Column(name: 'outcome', type: 'string', length: 16)]
        public readonly string $outcome,
        #[ORM\Column(name: 'error_code', type: 'string', length: 16, nullable: true)]
        public readonly ?string $errorCode,
        #[ORM\Column(name: 'flag', type: 'string', length: 16, nullable: true)]
        public readonly ?string $flag,
        #[ORM\Column(name: 'actor_id', type: 'string', length: 128, nullable: true)]
        public readonly ?string $actorId,
        #[ORM\Column(name: 'occurred_at', type: 'datetime_immutable')]
        public readonly DateTimeImmutable $occurredAt,
    ) {
    }
}
