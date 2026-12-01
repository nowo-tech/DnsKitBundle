<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Application;

use Nowo\DnsKitBundle\Domain\Dto\DnsCommandContext;
use Nowo\DnsKitBundle\Domain\Enum\DnsPermission;
use Nowo\DnsKitBundle\Domain\Exception\DnsAccessDeniedException;
use Nowo\DnsKitBundle\Domain\Port\DnsAccessCheckerInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsTenantGateInterface;
use Nowo\DnsKitBundle\Domain\Value\DnsSubjectRef;

/**
 * Runs first in every service method (contract section 8): the tenant gate (system runs included), then the access
 * checker (deny by default; a system run skips the person check only). The connection lookup by `(tenant, id)` that
 * follows turns a foreign id into "not found".
 */
final readonly class DnsKitGuard
{
    /**
     * Wires the host ports.
     */
    public function __construct(private DnsTenantGateInterface $gate, private DnsAccessCheckerInterface $checker)
    {
    }

    /**
     * Throws unless the tenant is enabled and the context may use the permission.
     *
     * @throws DnsAccessDeniedException `plan` (gate off) or `permission`
     */
    public function authorize(DnsCommandContext $context, DnsPermission $permission, ?DnsSubjectRef $subject = null): void
    {
        if (!$this->gate->isEnabled($context->tenant)) {
            throw new DnsAccessDeniedException(DnsAccessDeniedException::PLAN);
        }
        if (!$context->system && !$this->checker->isGranted($permission, $context->tenant, $context->actor, $subject)) {
            throw new DnsAccessDeniedException(DnsAccessDeniedException::PERMISSION);
        }
    }

    /**
     * Whether the context may use the permission on one subject (per-row filtering of lists, after
     * {@see self::authorize()} passed for the list itself): a system run may; a person needs the checker's answer.
     */
    public function permits(DnsCommandContext $context, DnsPermission $permission, DnsSubjectRef $subject): bool
    {
        return $context->system || $this->checker->isGranted($permission, $context->tenant, $context->actor, $subject);
    }
}
