<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Port;

use Nowo\DnsKitBundle\Domain\Value\TenantRef;

/**
 * The current tenant, for the console and the (0.2.0) UI defaults; services always take it from the context.
 */
interface DnsTenantResolverInterface
{
    /**
     * The current tenant, or null when none applies.
     */
    public function current(): ?TenantRef;
}
