<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Port;

use Nowo\DnsKitBundle\Domain\Value\TenantRef;

/**
 * Whether DNS management is enabled for a tenant (the plan module; Beacon `PlanFeatureGate`). Checked by every service
 * call, system runs included.
 */
interface DnsTenantGateInterface
{
    /**
     * Whether the tenant may use the kit.
     */
    public function isEnabled(TenantRef $tenant): bool;
}
