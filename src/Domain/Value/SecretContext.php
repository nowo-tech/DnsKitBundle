<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Value;

/**
 * What a sealed token belongs to: the purpose `dns.token`, the tenant and the connection. Bound into the ciphertext as
 * additional authenticated data ({@see self::aad()}), so a sealed token copied to another tenant or connection row
 * does not open (contract section 7.3).
 */
final readonly class SecretContext
{
    /** Purpose of a provider API token. */
    public const DNS_TOKEN = 'dns.token';

    /**
     * Binds the context.
     */
    public function __construct(public TenantRef $tenant, public ConnectionId $connection, public string $purpose = self::DNS_TOKEN)
    {
    }

    /**
     * `nowo-dns-kit|v1|<purpose>|<tenant>|<connection>` (the tenant is an exact id without "|" ambiguity at a fixed
     * position: the connection id is a fixed-shape UUID at the end).
     */
    public function aad(): string
    {
        return 'nowo-dns-kit|v1|' . $this->purpose . '|' . $this->tenant->value . '|' . $this->connection->value;
    }
}
