<?php

declare(strict_types=1);

namespace App\Adapter\Http\Account;

use App\Adapter\Http\Security\Account\AccountAuthAttempts;
use App\Adapter\Persistence\Account\DbalFirstAdminProgress;
use Fight\AccessControl\Domain\AccessControl\Authorization\AuthenticatedUserPrincipal;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\AccessControl\Domain\AccessControl\User\UserRepository;
use Fight\Common\Application\Error\Exception\PermissionDenied;
use Fight\Common\Application\Error\Exception\ResourceNotFound;
use Fight\Common\Application\Error\Exception\ServiceUnavailable;
use Fight\Common\Application\Error\Exception\StateConflict;
use Fight\Common\Application\Messaging\Event\EventDispatchFailed;
use Fight\Common\Domain\Messaging\Command\Command;

/**
 * Class InvitationRecovery
 */
final readonly class InvitationRecovery
{
    public const string PERMISSION = 'MANAGE_USER_INVITATIONS';

    /**
     * Constructs InvitationRecovery
     */
    public function __construct(
        private AccountAuthAttempts $attempts,
        private UserRepository $users,
        private DbalFirstAdminProgress $bootstrap,
        private AccountAdministrationCommit $commit
    ) {
    }

    /**
     * Reconciles only a known invitation outside the pending bootstrap reservation
     *
     * @phpstan-param 'retry'|'resend'|'email' $operation
     */
    public function execute(
        AuthenticatedUserPrincipal $principal,
        UserId $target,
        string $operation,
        Command $command
    ): void {
        if ($this->users->getById($target) === null || $this->bootstrap->isPending($target)) {
            throw new PermissionDenied();
        }

        $this->attempts->checkInvitationRecovery($principal->getUserId(), $target, $operation);
        try {
            $this->commit->execute($principal, self::PERMISSION, $command, function () use ($target): void {
                if (!$this->commit->lockUser($target) || $this->bootstrap->isPending($target)) {
                    throw new PermissionDenied();
                }
            });
        } catch (EventDispatchFailed) {
            throw new ServiceUnavailable();
        } catch (ResourceNotFound) {
            throw new StateConflict();
        }
    }
}
