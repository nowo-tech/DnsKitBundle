<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Infrastructure\Support;

use Nowo\DnsKitBundle\Domain\Port\DnsTenantGateInterface;
use Nowo\DnsKitBundle\Domain\Value\TenantRef;

/**
 * The default {@see DnsTenantGateInterface}: every tenant is enabled (hosts without plans). Beacon aliases its plan
 * gate.
 */
final readonly class AlwaysEnabledDnsTenantGate implements DnsTenantGateInterface
{
    /**
     * {@inheritDoc}
     */
    public function isEnabled(TenantRef $tenant): bool
    {
        return true;
    }
}
