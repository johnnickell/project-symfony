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
 * Class AccountCatalogReferences
 *
 * Resolves the referenced definitions required by account administration.
 */
final readonly class AccountCatalogReferences
{
    /**
     * Constructs AccountCatalogReferences
     */
    public function __construct(private QueryBus $queries)
    {
    }

    /**
     * Resolves each referenced Role once per response and fails closed on incomplete presentation
     *
     * @phpstan-param iterable<UserView> $records
     *
     * @return array<string, RoleView>
     */
    public function userRoles(iterable $records): array
    {
        $roles = [];
        $names = [];
        foreach ($records as $record) {
            foreach ($record->getRoleIds() as $id) {
                $key = $id->toString();
                if (isset($roles[$key])) {
                    continue;
                }

                try {
                    $role = $this->queries->fetch(new GetRoleById($id));
                } catch (ResourceNotFound $error) {
                    throw new LogicException('User role details are unavailable.', previous: $error);
                }

                if (!$role instanceof RoleView || !$role->getRoleId()->equals($id)) {
                    throw new LogicException('User role details are unavailable.');
                }

                $name = $role->getName()->toString();
                if (isset($names[$name])) {
                    throw new LogicException('User role details are unavailable.');
                }

                $names[$name] = true;
                $roles[$key] = $role;
            }
        }

        return $roles;
    }

    /**
     * Reads Permission membership at the exact revision the caller confirmed
     */
    public function roleHasPermission(RoleId $id, RoleRevision $revision, PermissionId $permission): bool
    {
        $role = $this->queries->fetch(new GetRoleById($id));
        if (!$role instanceof RoleView || !$role->getRoleId()->equals($id)) {
            throw new LogicException('Role details are unavailable.');
        }

        if (!$role->getRevision()->equals($revision)) {
            throw new StateConflict();
        }

        return array_any(
            $role->getPermissionIds(),
            static fn(PermissionId $assigned): bool => $assigned->equals($permission)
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
        foreach ($role->getPermissionIds() as $id) {
            $permission = $this->queries->fetch(new GetPermissionById($id));
            if (!$permission instanceof PermissionView || !$permission->getPermissionId()->equals($id)) {
                throw new LogicException('Assigned permission details are unavailable.');
            }

            $permissions[] = $permission;
        }

        return $permissions;
    }
}
