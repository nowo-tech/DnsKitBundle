<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Infrastructure\Symfony\Security;

use Nowo\DnsKitBundle\Domain\Enum\DnsPermission;
use Nowo\DnsKitBundle\Domain\Port\DnsAccessCheckerInterface;
use Nowo\DnsKitBundle\Domain\Value\ActorRef;
use Nowo\DnsKitBundle\Domain\Value\DnsSubjectRef;
use Nowo\DnsKitBundle\Domain\Value\TenantRef;

/**
 * Grants everything (`security.access_checker: allow_all`; demos only, the configuration requires
 * `allow_unauthenticated: true` with it).
 */
final readonly class AllowAllDnsAccessChecker implements DnsAccessCheckerInterface
{
    /**
     * {@inheritDoc}
     */
    public function isGranted(DnsPermission $permission, TenantRef $tenant, ?ActorRef $actor, ?DnsSubjectRef $subject = null): bool
    {
        return true;
    }
}
