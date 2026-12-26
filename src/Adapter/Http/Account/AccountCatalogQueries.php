<?php

declare(strict_types=1);

namespace App\Adapter\Http\Account;

use Fight\AccessControl\Domain\AccessControl\Permission\PermissionId;
use Fight\AccessControl\Domain\AccessControl\Permission\Query\GetPermissionById;
use Fight\AccessControl\Domain\AccessControl\Permission\Query\PermissionView;
use Fight\AccessControl\Domain\AccessControl\Role\Query\GetRoleById;
use Fight\AccessControl\Domain\AccessControl\Role\Query\RoleView;
use Fight\AccessControl\Domain\AccessControl\Role\RoleId;
use Fight\AccessControl\Domain\AccessControl\Role\RoleRevision;
use Fight\AccessControl\Domain\AccessControl\User\Query\UserView;
use Fight\Common\Application\Error\Exception\ResourceNotFound;
use Fight\Common\Application\Error\Exception\StateConflict;
use Fight\Common\Application\Messaging\Query\QueryBus;
use LogicException;

/**
 * Class AccountCatalogQueries
 *
 * Resolves the referenced definitions required by account administration.
 */
final readonly class AccountCatalogQueries
{
    /**
     * Constructs AccountCatalogQueries
     */
    public function __construct(private QueryBus $queryBus)
    {
    }

    /**
     * Resolves each referenced Role once per response and fails closed on incomplete presentation
     *
     * @phpstan-param iterable<UserView> $userViews
     *
     * @return array<string, RoleView>
     */
    public function userRoles(iterable $userViews): array
    {
        $rolesById = [];
        $seenRoleNames = [];
        foreach ($userViews as $userView) {
            foreach ($userView->getRoleIds() as $roleId) {
                $roleKey = $roleId->toString();
                if (isset($rolesById[$roleKey])) {
                    continue;
                }

                try {
                    $role = $this->queryBus->fetch(new GetRoleById($roleId));
                } catch (ResourceNotFound $error) {
                    throw new LogicException('User role details are unavailable.', previous: $error);
                }

                if (!$role instanceof RoleView || !$role->getRoleId()->equals($roleId)) {
                    throw new LogicException('User role details are unavailable.');
                }

                $roleName = $role->getName()->toString();
                if (isset($seenRoleNames[$roleName])) {
                    throw new LogicException('User role details are unavailable.');
                }

                $seenRoleNames[$roleName] = true;
                $rolesById[$roleKey] = $role;
            }
        }

        return $rolesById;
    }

    /**
     * Reads Permission membership at the exact revision the caller confirmed
     */
    public function roleHasPermission(
        RoleId $roleId,
        RoleRevision $expectedRoleRevision,
        PermissionId $permissionId
    ): bool {
        $role = $this->queryBus->fetch(new GetRoleById($roleId));
        if (!$role instanceof RoleView || !$role->getRoleId()->equals($roleId)) {
            throw new LogicException('Role details are unavailable.');
        }

        if (!$role->getRevision()->equals($expectedRoleRevision)) {
            throw new StateConflict();
        }

        return array_any(
            $role->getPermissionIds(),
            static fn(PermissionId $assignedPermissionId): bool => $assignedPermissionId->equals($permissionId)
        );
    }

    /**
     * Resolves only Permission definitions actually assigned to the current Role revision
     *
     * @return list<PermissionView>
     */
    public function assignedPermissions(RoleView $role): array
    {
        $permissions = [];
        foreach ($role->getPermissionIds() as $permissionId) {
            $permission = $this->queryBus->fetch(new GetPermissionById($permissionId));
            if (!$permission instanceof PermissionView || !$permission->getPermissionId()->equals($permissionId)) {
                throw new LogicException('Assigned permission details are unavailable.');
            }

            $permissions[] = $permission;
        }

        return $permissions;
    }
}
