<?php

declare(strict_types=1);

namespace App\Adapter\Http\Account;

use App\Adapter\Http\Security\Account\ProtectedAccountAccess;
use App\Application\Account\ManagedAccountPolicy;
use Doctrine\DBAL\Connection;
use Fight\AccessControl\Domain\AccessControl\Authorization\AuthenticatedUserPrincipal;
use Fight\AccessControl\Domain\AccessControl\Role\Role;
use Fight\AccessControl\Domain\AccessControl\Role\RoleId;
use Fight\AccessControl\Domain\AccessControl\Role\RoleRepository;
use Fight\AccessControl\Domain\AccessControl\User\Command\AssignRoleToUser;
use Fight\AccessControl\Domain\AccessControl\User\Command\DisableUser;
use Fight\AccessControl\Domain\AccessControl\User\Command\EnableUser;
use Fight\AccessControl\Domain\AccessControl\User\Command\RemoveRoleFromUser;
use Fight\AccessControl\Domain\AccessControl\User\Command\RestoreUser;
use Fight\AccessControl\Domain\AccessControl\User\User;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\AccessControl\Domain\AccessControl\User\UserRepository;
use Fight\AccessControl\Domain\AccessControl\User\UserState;
use Fight\Common\Application\Error\Exception\InvalidInput;
use Fight\Common\Application\Error\Exception\ResourceNotFound;
use Fight\Common\Application\Error\Exception\StateConflict;
use LogicException;

/**
 * Class UserAdministration
 *
 * Enforces installation target policy without replacing the released User mutations.
 */
final readonly class UserAdministration
{
    /**
     * Constructs UserAdministration
     */
    public function __construct(
        private Connection $connection,
        private AccountAdministrationCommit $commit,
        private ManagedAccountPolicy $managedAccountPolicy,
        private ProtectedAccountAccess $access,
        private UserRepository $users,
        private RoleRepository $roles
    ) {
    }

    /**
     * Dispatches lifecycle changes after checking the exact target inside the owner transaction
     */
    public function changeLifecycle(
        AuthenticatedUserPrincipal $actor,
        UserLifecycleOperation $operation,
        UserId $target,
        DisableUser|EnableUser|RestoreUser $command
    ): void {
        $this->commit->execute($actor, $operation->permission(), $command, function () use (
            $actor,
            $target,
            $operation
        ): void {
            if ($operation !== UserLifecycleOperation::RESTORE && $target->equals($actor->getUserId())) {
                throw new StateConflict();
            }

            $user = $this->lockedTarget($target);
            if ($user === null) {
                throw new StateConflict();
            }

            if ($operation === UserLifecycleOperation::DISABLE && $user->getState() === UserState::ACTIVE) {
                $this->preventLastAdminDisable($user);
            }
        });
    }

    /**
     * Dispatches assignment to another active User, with separate elevation admission
     */
    public function changeAssignment(
        AuthenticatedUserPrincipal $actor,
        UserId $target,
        RoleId $roleId,
        bool $assign,
        bool $confirmElevation
    ): void {
        $id = $actor->getUserId();
        $command = match ($assign) {
            true  => new AssignRoleToUser($id, $target, $roleId),
            false => new RemoveRoleFromUser($id, $target, $roleId)
        };
        $this->commit->execute($actor, 'MANAGE_USER_ROLES', $command, function () use (
            $id,
            $target,
            $roleId,
            $assign,
            $confirmElevation
        ): void {
            if ($target->equals($id)) {
                throw new StateConflict();
            }

            $user = $this->lockedTarget($target);
            if ($user === null) {
                throw new ResourceNotFound();
            }

            if ($user->getState() !== UserState::ACTIVE) {
                throw new StateConflict();
            }

            $role = $this->roles->getById($roleId);
            if ($role === null) {
                throw new ResourceNotFound();
            }

            if (!$role->getId()->equals($roleId)) {
                throw new StateConflict();
            }

            $adminId = ManagedAccountPolicy::ROLE_IDS[Role::SUPER_ADMIN_NAME];
            if ($roleId->toString() === $adminId || $role->getName()->toString() === Role::SUPER_ADMIN_NAME) {
                if (!$assign || $roleId->toString() !== $adminId) {
                    throw new StateConflict();
                }

                $this->access->requirePermission('ASSIGN_SUPER_ADMIN');
                if (!$confirmElevation) {
                    throw new InvalidInput();
                }

                $this->superAdmin();
            }
        });
    }

    /**
     * Resolves only a still-current target after its identity row has been locked
     */
    private function lockedTarget(UserId $target): ?User
    {
        $user = $this->commit->lockUser($target) ? $this->users->getById($target) : null;

        return $user?->getId()->equals($target) ? $user : null;
    }

    /**
     * Rejects disabling the last active Super Admin under the catalog fence
     */
    private function preventLastAdminDisable(User $user): void
    {
        $adminId = ManagedAccountPolicy::ROLE_IDS[Role::SUPER_ADMIN_NAME];
        if (!array_any($user->getRoleIds(), static fn(RoleId $id): bool => $id->toString() === $adminId)) {
            return;
        }

        $this->superAdmin();
        $sql = <<<'SQL'
            SELECT 1 FROM users
            WHERE id <> ? AND state = ? AND jsonb_exists(role_ids, ?) LIMIT 1
            SQL;
        $other = $this->connection->fetchOne($sql, [$user->getId()->toString(), UserState::ACTIVE->value, $adminId]);
        if ($other === false) {
            throw new StateConflict();
        }
    }

    /**
     * Fails closed if the installation does not have its exact elevated definition
     */
    private function superAdmin(): void
    {
        try {
            $this->managedAccountPolicy->superAdmin();
        } catch (LogicException) {
            throw new StateConflict();
        }
    }
}
