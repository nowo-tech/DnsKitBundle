<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Infrastructure\Doctrine\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Nowo\DnsKitBundle\Infrastructure\Dbal\DbalConnectionStore;

/**
 * Read-only mapping of `<prefix>dns_connection` (contract section 6.2, plus the `slot` column of the per-tenant cap).
 * Written through DBAL only ({@see DbalConnectionStore}); XML twin in `Resources/config/doctrine`. `token_sealed`
 * holds the sealed envelope only: no column holds a token in clear or a hash usable for lookup.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'dns_connection')]
#[ORM\UniqueConstraint(name: 'dns_connection_tenant_label', columns: ['tenant_id', 'label_key'])]
#[ORM\UniqueConstraint(name: 'dns_connection_tenant_slot', columns: ['tenant_id', 'slot'])]
#[ORM\Index(name: 'dns_connection_tenant_status', columns: ['tenant_id', 'status'])]
class DnsConnection
{
    /**
     * Mapping only; rows come from DBAL.
     *
     * @param array<string, string> $scopes
     * @param list<array{id: string, name: string}> $accounts
     */
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(name: 'id', type: 'string', length: 36)]
        public readonly string $id,
        #[ORM\Column(name: 'tenant_id', type: 'string', length: 128)]
        public readonly string $tenantId,
        #[ORM\Column(name: 'provider', type: 'string', length: 32)]
        public readonly string $provider,
        #[ORM\Column(name: 'label', type: 'string', length: 80)]
        public readonly string $label,
        #[ORM\Column(name: 'label_key', type: 'string', length: 80)]
        public readonly string $labelKey,
        #[ORM\Column(name: 'slot', type: 'smallint')]
        public readonly int $slot,
        #[ORM\Column(name: 'token_sealed', type: 'text')]
        public readonly string $tokenSealed,
        #[ORM\Column(name: 'token_key_id', type: 'string', length: 16)]
        public readonly string $tokenKeyId,
        #[ORM\Column(name: 'token_last4', type: 'string', length: 4)]
        public readonly string $tokenLast4,
        #[ORM\Column(name: 'provider_token_id', type: 'string', length: 64, nullable: true)]
        public readonly ?string $providerTokenId,
        #[ORM\Column(name: 'token_status', type: 'string', length: 16)]
        public readonly string $tokenStatus,
        #[ORM\Column(name: 'token_expires_on', type: 'datetime_immutable', nullable: true)]
        public readonly ?DateTimeImmutable $tokenExpiresOn,
        #[ORM\Column(name: 'scopes', type: 'json')]
        public readonly array $scopes,
        #[ORM\Column(name: 'accounts', type: 'json')]
        public readonly array $accounts,
        #[ORM\Column(name: 'checked_at', type: 'datetime_immutable', nullable: true)]
        public readonly ?DateTimeImmutable $checkedAt,
        #[ORM\Column(name: 'status', type: 'string', length: 16)]
        public readonly string $status,
        #[ORM\Column(name: 'created_by', type: 'string', length: 128, nullable: true)]
        public readonly ?string $createdBy,
        #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
        public readonly DateTimeImmutable $createdAt,
        #[ORM\Column(name: 'updated_by', type: 'string', length: 128, nullable: true)]
        public readonly ?string $updatedBy,
        #[ORM\Column(name: 'updated_at', type: 'datetime_immutable')]
        public readonly DateTimeImmutable $updatedAt,
        #[ORM\Column(name: 'version', type: 'integer')]
        public readonly int $version,
    ) {
    }
}
