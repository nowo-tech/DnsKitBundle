<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Infrastructure\Symfony\Security;

use Nowo\DnsKitBundle\Domain\Enum\DnsPermission;
use Nowo\DnsKitBundle\Domain\Port\DnsAccessCheckerInterface;
use Nowo\DnsKitBundle\Domain\Value\ActorRef;
use Nowo\DnsKitBundle\Domain\Value\DnsSubjectRef;
use Nowo\DnsKitBundle\Domain\Value\TenantRef;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;
use Symfony\Component\Security\Core\User\UserInterface;

use function array_intersect;

/**
 * The default {@see DnsAccessCheckerInterface} (REQ-UI-002 house access pattern) for single-tenant hosts: the
 * current Symfony token (its role names, so a host authenticator that narrows the roles is respected, ZFN-I3)
 * must hold one of `security.access_roles`, then one of the permission's roles —
 * `dashboard_roles` (View), `manage_roles` (Create, Edit, Delete), `settings_roles` (ManageConnections). Every
 * list defaults to nobody except `access_roles`; the role hierarchy applies; the user must be the actor of the
 * context. Tenant-agnostic: multi-tenant hosts alias their own checker. Deny by default.
 *
 * It never looks at the tenant: a multi-tenant host must alias a membership-aware checker.
 */
final readonly class ConfigurableDnsAccessChecker implements DnsAccessCheckerInterface
{
    /**
     * @param list<string> $accessRoles
     * @param array{dashboard: list<string>, manage: list<string>, settings: list<string>} $roles
     */
    public function __construct(
        private array $accessRoles,
        private array $roles,
        private ?TokenStorageInterface $tokens = null,
        private ?RoleHierarchyInterface $roleHierarchy = null,
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function isGranted(DnsPermission $permission, TenantRef $tenant, ?ActorRef $actor, ?DnsSubjectRef $subject = null): bool
    {
        $token = $this->tokens?->getToken();
        $user  = $token?->getUser();
        if (!$token instanceof TokenInterface || !$user instanceof UserInterface || !$actor instanceof ActorRef || $user->getUserIdentifier() !== $actor->value) {
            return false;
        }
        $roles = match ($permission) {
            DnsPermission::View                                               => $this->roles['dashboard'],
            DnsPermission::Create, DnsPermission::Edit, DnsPermission::Delete => $this->roles['manage'],
            DnsPermission::ManageConnections                                  => $this->roles['settings'],
        };

        return $this->holds($token, $this->accessRoles) && $this->holds($token, $roles);
    }

    /**
     * Whether the user holds one of the roles.
     *
     * @param list<string> $roles
     */
    private function holds(TokenInterface $token, array $roles): bool
    {
        if ($roles === []) {
            return false;
        }
        $held = $token->getRoleNames();
        if ($this->roleHierarchy instanceof RoleHierarchyInterface) {
            $held = $this->roleHierarchy->getReachableRoleNames($held);
        }

        return array_intersect($held, $roles) !== [];
    }
}
