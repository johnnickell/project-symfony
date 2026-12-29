<?php

declare(strict_types=1);

namespace App\Adapter\Http\Account;

use Fight\AccessControl\Application\AccessControl\RefreshSession\Service\SessionAdministrationAuthorization;
use Fight\AccessControl\Domain\AccessControl\Authorization\AuthenticatedUserPrincipal;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionName;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionRepository;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionTier;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Exception\SessionAdministrationAuthorizationException;
use Fight\AccessControl\Domain\AccessControl\Role\Role;
use Fight\AccessControl\Domain\AccessControl\Role\RoleName;
use Fight\AccessControl\Domain\AccessControl\Role\RoleRepository;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\AccessControl\Domain\AccessControl\User\UserRepository;

/**
 * Class SessionAdministration
 *
 * Checks managed authority at admission and supplies exact target validation to the package
 */
final readonly class SessionAdministration implements SessionAdministrationAuthorization
{
    /**
     * Constructs SessionAdministration
     */
    public function __construct(
        private UserRepository $users,
        private RoleRepository $roles,
        private PermissionRepository $permissions
    ) {
    }

    /**
     * Requires the managed session permission for an eligible target before dispatch
     */
    public function admit(AuthenticatedUserPrincipal $actor, UserId $userId, string $permissionName): void
    {
        $this->assertCanManageSessions($actor->getUserId(), $userId);
        $required = PermissionName::fromString($permissionName);
        $name = RoleName::fromString(Role::SUPER_ADMIN_NAME);
        $role = $this->roles->getByName($name);
        $permission = $this->permissions->getByName($required);
        if (
            $role === null || !$role->isManaged() || !$role->getName()->equals($name)
            || !array_any(
                $actor->getRoles(),
                static fn($assigned): bool => $assigned->getId()->equals($role->getId())
            )
            || $permission === null || !$permission->isManaged() || !$permission->getName()->equals($required)
            || $permission->getTier() !== PermissionTier::SUPER_ADMIN_ONLY
            || !$role->hasPermission($permission->getId())
        ) {
            throw new SessionAdministrationAuthorizationException();
        }
    }

    /**
     * Validates target identity when the released package invokes its session port
     */
    public function assertCanManageSessions(UserId $actorId, UserId $userId): void
    {
        $target = $this->users->getById($userId);
        if ($actorId->equals($userId) || $target === null || !$target->getId()->equals($userId)) {
            throw new SessionAdministrationAuthorizationException();
        }
    }
}
