<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Port;

use Nowo\DnsKitBundle\Domain\Enum\DnsPermission;
use Nowo\DnsKitBundle\Domain\Value\ActorRef;
use Nowo\DnsKitBundle\Domain\Value\DnsSubjectRef;
use Nowo\DnsKitBundle\Domain\Value\TenantRef;

/**
 * The host's permission check (contract section 7.3). Deny by default. Beacon maps the permissions to
 * `domains.view|create|edit|delete|connections` in the entered billing account.
 */
interface DnsAccessCheckerInterface
{
    /**
     * Whether the actor may use the permission in the tenant, optionally on one connection / zone / record.
     */
    public function isGranted(DnsPermission $permission, TenantRef $tenant, ?ActorRef $actor, ?DnsSubjectRef $subject = null): bool;
}
