<?php

declare(strict_types=1);

namespace App\Adapter\Http\Account;

use App\Adapter\Http\Security\Account\ProtectedAccountAccess;
use App\Adapter\Persistence\Access\AccountCatalogWriteLock;
use App\Adapter\Persistence\Access\GuardedAccountCommit;
use Closure;
use Doctrine\DBAL\Connection;
use Fight\AccessControl\Domain\AccessControl\Authorization\AuthenticatedUserPrincipal;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionId;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Application\Error\Exception\AuthenticationRequired;
use Fight\Common\Application\Error\Exception\PermissionDenied;
use Fight\Common\Application\Messaging\Command\CommandBus;
use Fight\Common\Domain\Messaging\Command\Command;

/**
 * Class AccountAdministrationCommit
 *
 * Rechecks the acting human while the owning mutation holds the authority locks.
 */
final readonly class AccountAdministrationCommit
{
    /**
     * Constructs AccountAdministrationCommit
     *
     * @phpstan-param Closure(UserId): bool $lockUserForWrite
     * @phpstan-param Closure(RefreshSessionId): bool $lockRefreshSessionForWrite
     */
    public function __construct(
        private Connection $connection,
        private Closure $lockUserForWrite,
        private Closure $lockRefreshSessionForWrite,
        private ProtectedAccountAccess $protectedAccountAccess,
        private GuardedAccountCommit $commit,
        private CommandBus $commands
    ) {
    }

    /**
     * Checks one authorized dispatch before package work and releases locks before notification
     *
     * @phpstan-param (Closure(): void)|null $checkTarget
     */
    public function execute(
        AuthenticatedUserPrincipal $actor,
        string $permission,
        Command $command,
        ?Closure $checkTarget = null
    ): void {
        $this->commit->dispatch(function () use ($actor, $permission, $checkTarget): void {
            AccountCatalogWriteLock::lock($this->connection);
            if (
                !$this->lockUser($actor->getUserId())
                || !($this->lockRefreshSessionForWrite)($actor->getRefreshSessionId())
            ) {
                throw new AuthenticationRequired();
            }

            $current = $this->protectedAccountAccess->requirePermission($permission);
            if (
                !$current->getUserId()->equals($actor->getUserId())
                || !$current->getRefreshSessionId()->equals($actor->getRefreshSessionId())
            ) {
                throw new PermissionDenied();
            }

            if ($checkTarget !== null) {
                $checkTarget();
            }
        }, fn() => $this->commands->execute($command));
    }

    /**
     * Acquires the target lock after the catalog and actor while the package transaction is active
     */
    public function lockUser(UserId $id): bool
    {
        return ($this->lockUserForWrite)($id);
    }
}
