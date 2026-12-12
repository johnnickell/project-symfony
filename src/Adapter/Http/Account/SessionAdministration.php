<?php

declare(strict_types=1);

namespace App\Adapter\Http\Account;

use App\Adapter\Http\Security\Account\ProtectedAccountAccess;
use Fight\AccessControl\Application\AccessControl\RefreshSession\Service\SessionAdministrationAuthorization;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionName;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionRepository;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionTier;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Exception\SessionAdministrationAuthorizationException;
use Fight\AccessControl\Domain\AccessControl\Role\Role;
use Fight\AccessControl\Domain\AccessControl\Role\RoleName;
use Fight\AccessControl\Domain\AccessControl\Role\RoleRepository;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\AccessControl\Domain\AccessControl\User\UserRepository;
use Fight\Common\Application\Error\Exception\AuthenticationRequired;
use Fight\Common\Application\Error\Exception\PermissionDenied;

/**
 * Class SessionAdministration
 *
 * Supplies the package with an operation-specific installation authority check
 */
final readonly class SessionAdministration implements SessionAdministrationAuthorization
{
    /**
     * Constructs SessionAdministration
     */
    public function __construct(
        private ProtectedAccountAccess $access,
        private UserRepository $users,
        private RoleRepository $roles,
        private PermissionRepository $permissions,
        private string $required
    ) {
    }

    /**
     * @inheritDoc
     */
    public function assertCanManageSessions(UserId $actorId, UserId $userId): void
    {
        try {
            $actor = $this->access->requirePermission($this->required);
        } catch (AuthenticationRequired | PermissionDenied) {
            throw new SessionAdministrationAuthorizationException();
        }

        $required = PermissionName::fromString($this->required);
        $name = RoleName::fromString(Role::SUPER_ADMIN_NAME);
        $role = $this->roles->getByName($name);
        $permission = $this->permissions->getByName($required);
        $target = $this->users->getById($userId);
        if (
            !$actor->getUserId()->equals($actorId) || $actorId->equals($userId)
            || $target === null || !$target->getId()->equals($userId)
            || $role === null || !$role->isManaged() || !$role->getName()->equals($name)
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
}
