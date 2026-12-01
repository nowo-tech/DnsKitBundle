<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Application;

use Nowo\DnsKitBundle\Domain\Dto\DnsCommandContext;
use Nowo\DnsKitBundle\Domain\Enum\DnsPermission;
use Nowo\DnsKitBundle\Domain\Exception\DnsAccessDeniedException;
use Nowo\DnsKitBundle\Domain\Exception\DnsNotFoundException;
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
     * Throws unless the tenant is enabled and the context may use the permission on the subject. A refusal of an
     * object the person may not even view (the permission itself is granted, `View` on the subject is not) answers
     * like an unknown id: "not found" (0.2.1, audits ZGE-L2 / ZGH-L3), so a hidden connection, zone or record is never
     * told apart from a missing one; a refusal of an object the person can view stays "forbidden".
     *
     * @throws DnsAccessDeniedException `plan` (gate off) or `permission` (the permission refused, the object visible)
     * @throws DnsNotFoundException the permission is granted but the subject is hidden (no `View` on it)
     */
    public function authorize(DnsCommandContext $context, DnsPermission $permission, ?DnsSubjectRef $subject = null): void
    {
        if (!$this->gate->isEnabled($context->tenant)) {
            throw new DnsAccessDeniedException(DnsAccessDeniedException::PLAN);
        }
        if ($context->system || $this->checker->isGranted($permission, $context->tenant, $context->actor, $subject)) {
            return;
        }
        if ($subject instanceof DnsSubjectRef && $this->checker->isGranted($permission, $context->tenant, $context->actor) && !$this->checker->isGranted(DnsPermission::View, $context->tenant, $context->actor, $subject)) {
            // Hidden: the person may not even view this object, so it answers like an unknown id (ZGE-L2, ZGH-L3).
            throw new DnsNotFoundException();
        }

        throw new DnsAccessDeniedException(DnsAccessDeniedException::PERMISSION);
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
