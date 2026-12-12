<?php

declare(strict_types=1);

namespace App\Adapter\Http\Account;

use App\Adapter\Http\Security\Account\ProtectedAccountAccess;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionId;
use Fight\AccessControl\Domain\AccessControl\Permission\Query\GetPermissionById;
use Fight\AccessControl\Domain\AccessControl\Permission\Query\ListPermissions;
use Fight\AccessControl\Domain\AccessControl\Role\Query\GetRoleById;
use Fight\AccessControl\Domain\AccessControl\Role\Query\ListRoles;
use Fight\AccessControl\Domain\AccessControl\Role\RoleId;
use Fight\AccessControl\Domain\AccessControl\User\Query\GetUserById;
use Fight\AccessControl\Domain\AccessControl\User\Query\ListUsers;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Domain\Repository\Pagination;

/**
 * Enum AccountCatalog
 *
 * Identifies the three installation-wide administrative reads.
 */
enum AccountCatalog: string
{
    case USERS = 'users';
    case ROLES = 'roles';
    case PERMISSIONS = 'permissions';

    public const array READ_PERMISSIONS = [
        'users'       => 'READ_USERS',
        'roles'       => 'READ_ROLES',
        'permissions' => 'READ_PERMISSIONS'
    ];

    /**
     * Returns the exact independent read permission
     */
    public function permission(): string
    {
        return self::READ_PERMISSIONS[$this->value];
    }

    /**
     * Builds the released list query for this catalog
     */
    public function page(Pagination $pagination): ListUsers|ListRoles|ListPermissions
    {
        return match ($this) {
            self::USERS       => new ListUsers($pagination),
            self::ROLES       => new ListRoles($pagination),
            self::PERMISSIONS => new ListPermissions($pagination)
        };
    }

    /**
     * Builds the released lookup query for a canonical route identity
     */
    public function detail(string $id): GetUserById|GetRoleById|GetPermissionById
    {
        $id = ProtectedAccountAccess::canonicalId($id);

        return match ($this) {
            self::USERS       => new GetUserById(UserId::fromString($id)),
            self::ROLES       => new GetRoleById(RoleId::fromString($id)),
            self::PERMISSIONS => new GetPermissionById(PermissionId::fromString($id))
        };
    }
}
