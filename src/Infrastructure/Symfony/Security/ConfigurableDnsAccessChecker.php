<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Infrastructure\Symfony\Security;

use Nowo\DnsKitBundle\Domain\Enum\DnsPermission;
use Nowo\DnsKitBundle\Domain\Port\DnsAccessCheckerInterface;
use Nowo\DnsKitBundle\Domain\Value\ActorRef;
use Nowo\DnsKitBundle\Domain\Value\DnsSubjectRef;
use Nowo\DnsKitBundle\Domain\Value\TenantRef;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;
use Symfony\Component\Security\Core\User\UserInterface;

use function array_intersect;

/**
 * The default {@see DnsAccessCheckerInterface} (REQ-UI-002 house access pattern) for single-tenant hosts: the
 * current Symfony user must hold one of `security.access_roles`, then one of the permission's roles —
 * `dashboard_roles` (View), `manage_roles` (Create, Edit, Delete), `settings_roles` (ManageConnections). Every
 * list defaults to nobody except `access_roles`; the role hierarchy applies; the user must be the actor of the
 * context. Tenant-agnostic: multi-tenant hosts alias their own checker. Deny by default.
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
        $user = $this->tokens?->getToken()?->getUser();
        if (!$user instanceof UserInterface || !$actor instanceof ActorRef || $user->getUserIdentifier() !== $actor->value) {
            return false;
        }
        $roles = match ($permission) {
            DnsPermission::View                                               => $this->roles['dashboard'],
            DnsPermission::Create, DnsPermission::Edit, DnsPermission::Delete => $this->roles['manage'],
            DnsPermission::ManageConnections                                  => $this->roles['settings'],
        };

        return $this->holds($user, $this->accessRoles) && $this->holds($user, $roles);
    }

    /**
     * Whether the user holds one of the roles.
     *
     * @param list<string> $roles
     */
    private function holds(UserInterface $user, array $roles): bool
    {
        if ($roles === []) {
            return false;
        }
        $held = $user->getRoles();
        if ($this->roleHierarchy instanceof RoleHierarchyInterface) {
            $held = $this->roleHierarchy->getReachableRoleNames($held);
        }

        return array_intersect($held, $roles) !== [];
    }
}
