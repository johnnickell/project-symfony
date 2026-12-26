<?php

declare(strict_types=1);

namespace App\Application\Account;

use Fight\AccessControl\Domain\AccessControl\ManagedPolicy\ManagedPolicy;
use Fight\AccessControl\Domain\AccessControl\ManagedPolicy\ManagedRoleDefinition;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionId;
use Fight\AccessControl\Domain\AccessControl\Role\Role;
use Fight\AccessControl\Domain\AccessControl\Role\RoleRepository;
use LogicException;

/**
 * Class ManagedAccountPolicy
 *
 * Resolves the installed managed roles while the use cases need exact role definitions
 */
final readonly class ManagedAccountPolicy
{
    /**
     * Constructs ManagedAccountPolicy
     */
    public function __construct(private ManagedPolicy $policy, private RoleRepository $roleRepository)
    {
    }

    /**
     * Resolves the exact installed Super Admin definition
     */
    public function superAdmin(): Role
    {
        return $this->requireRole(Role::SUPER_ADMIN_NAME);
    }

    /**
     * Resolves the exact installed ordinary invitation role
     */
    public function ordinaryMember(): Role
    {
        return $this->requireRole('ROLE_USER');
    }

    /**
     * Checks the managed identity, name and full membership
     */
    private function requireRole(string $roleName): Role
    {
        $definition = array_find(
            $this->policy->getRoles(),
            static fn(ManagedRoleDefinition $definition): bool => $definition->getName()->toString() === $roleName
        );
        $roleId = $definition?->getId();
        $role = $roleId === null ? null : $this->roleRepository->getById($roleId);
        $permissionKey = static fn(PermissionId $id): string => $id->toString();
        $expectedPermissionIds = array_map($permissionKey, $definition?->getPermissionIds() ?? []);
        $currentPermissionIds = $role === null ? [] : array_map($permissionKey, $role->getPermissionIds());
        sort($expectedPermissionIds);
        sort($currentPermissionIds);
        if (
            $roleId === null || $role === null || !$role->getId()->equals($roleId) || !$role->isManaged()
            || $role->getName()->toString() !== $roleName || $currentPermissionIds !== $expectedPermissionIds
        ) {
            throw new LogicException('Bootstrap policy is unavailable.');
        }

        return $role;
    }
}
