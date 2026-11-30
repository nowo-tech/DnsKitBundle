<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Infrastructure\Support;

use Nowo\DnsKitBundle\Domain\Port\DnsTenantResolverInterface;
use Nowo\DnsKitBundle\Domain\Value\TenantRef;

/**
 * The default {@see DnsTenantResolverInterface} of a single-tenant host: always the tenant `default`.
 */
final readonly class SingleTenantResolver implements DnsTenantResolverInterface
{
    /** The single tenant's id. */
    public const DEFAULT = 'default';

    /**
     * {@inheritDoc}
     */
    public function current(): TenantRef
    {
        return new TenantRef(self::DEFAULT);
    }
}
