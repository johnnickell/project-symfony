<?php

declare(strict_types=1);

namespace App\Adapter\Http\Account;

use App\Adapter\Persistence\Access\AccountCatalogWriteLock;
use App\Adapter\Persistence\Access\GuardedAccountCommit;
use App\Application\Account\ManagedAccountPolicy;
use Closure;
use Doctrine\DBAL\Connection;
use Fight\AccessControl\Domain\AccessControl\Authorization\AuthenticatedUserPrincipal;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionName;
use Fight\AccessControl\Domain\AccessControl\Role\Role;
use Fight\AccessControl\Domain\AccessControl\Role\RoleId;
use Fight\AccessControl\Domain\AccessControl\Role\RoleRepository;
use Fight\AccessControl\Domain\AccessControl\User\Command\AssignRoleToUser;
use Fight\AccessControl\Domain\AccessControl\User\Command\DisableUser;
use Fight\AccessControl\Domain\AccessControl\User\Command\RemoveRoleFromUser;
use Fight\AccessControl\Domain\AccessControl\User\User;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\AccessControl\Domain\AccessControl\User\UserRepository;
use Fight\AccessControl\Domain\AccessControl\User\UserState;
use Fight\Common\Application\Error\Exception\InvalidInput;
use Fight\Common\Application\Error\Exception\PermissionDenied;
use Fight\Common\Application\Error\Exception\ResourceNotFound;
use Fight\Common\Application\Error\Exception\StateConflict;
use Fight\Common\Application\Messaging\Command\CommandBus;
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
     *
     * @phpstan-param Closure(UserId): bool $lockUserForWrite
     */
    public function __construct(
        private Connection $connection,
        private GuardedAccountCommit $commit,
        private CommandBus $commands,
        private Closure $lockUserForWrite,
        private ManagedAccountPolicy $managedAccountPolicy,
        private UserRepository $users,
        private RoleRepository $roles
    ) {
    }

    /**
     * Checks last-active-Super-Admin eligibility during the package disablement transaction
     */
    public function disable(DisableUser $command): void
    {
        $this->commit->dispatch(function () use ($command): void {
            AccountCatalogWriteLock::lock($this->connection);
            $user = $this->lockedTarget($command->getUserId());
            if ($user === null) {
                throw new StateConflict();
            }

            if ($user->getState() === UserState::ACTIVE) {
                $this->preventLastAdminDisable($user);
            }
        }, fn() => $this->commands->execute($command));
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
        if ($target->equals($id)) {
            throw new StateConflict();
        }

        $elevated = $roleId->toString() === ManagedAccountPolicy::ROLE_IDS[Role::SUPER_ADMIN_NAME];
        if ($elevated) {
            // Preserve target and role error precedence for requests to elevate another user.
            $this->assertActiveTarget($target, $this->users->getById($target));
            $this->assignmentRole($roleId, $assign, true);
            if (!$actor->hasPermission(PermissionName::fromString('ASSIGN_SUPER_ADMIN'))) {
                throw new PermissionDenied();
            }

            if (!$confirmElevation) {
                throw new InvalidInput();
            }
        }

        $command = match ($assign) {
            true  => new AssignRoleToUser($id, $target, $roleId),
            false => new RemoveRoleFromUser($id, $target, $roleId)
        };
        $this->commit->dispatch(function () use ($target, $roleId, $assign, $elevated): void {
            AccountCatalogWriteLock::lock($this->connection);
            $this->assertActiveTarget($target, $this->lockedTarget($target));
            $this->assignmentRole($roleId, $assign, $elevated);
            if ($elevated) {
                $this->superAdmin();
            }
        }, fn() => $this->commands->execute($command));
    }

    /**
     * Requires the exact active user for assignment
     */
    private function assertActiveTarget(UserId $target, ?User $user): void
    {
        if ($user === null || !$user->getId()->equals($target)) {
            throw new ResourceNotFound();
        }

        if ($user->getState() !== UserState::ACTIVE) {
            throw new StateConflict();
        }
    }

    /**
     * Checks managed role eligibility against the exact role identity
     */
    private function assignmentRole(RoleId $roleId, bool $assign, bool $elevated): void
    {
        $role = $this->roles->getById($roleId);
        if ($role === null) {
            throw new ResourceNotFound();
        }

        if (
            !$role->getId()->equals($roleId)
            || ($elevated && !$assign)
            || (!$elevated && $role->getName()->toString() === Role::SUPER_ADMIN_NAME)
        ) {
            throw new StateConflict();
        }
    }

    /**
     * Resolves only a still-current target after its identity row has been locked
     */
    private function lockedTarget(UserId $target): ?User
    {
        $user = ($this->lockUserForWrite)($target) ? $this->users->getById($target) : null;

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
