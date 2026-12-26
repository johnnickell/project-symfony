<?php

declare(strict_types=1);

namespace App\Adapter\Http\Account;

use App\Adapter\Http\Security\Account\AccountAuthAttempts;
use App\Adapter\Persistence\Access\GuardedAccountCommit;
use Closure;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Query\FindInvitationDeliveryStatus;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Query\InvitationDeliveryStatusView;
use Fight\AccessControl\Domain\AccessControl\Authorization\AuthenticatedUserPrincipal;
use Fight\AccessControl\Domain\AccessControl\User\Command\CorrectPendingInvitation;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\AccessControl\Domain\AccessControl\User\UserRepository;
use Fight\Common\Application\Error\Exception\PermissionDenied;
use Fight\Common\Application\Error\Exception\ResourceNotFound;
use Fight\Common\Application\Error\Exception\ServiceUnavailable;
use Fight\Common\Application\Error\Exception\StateConflict;
use Fight\Common\Application\Messaging\Command\CommandBus;
use Fight\Common\Application\Messaging\Event\EventDispatchFailed;
use Fight\Common\Application\Messaging\Query\QueryBus;
use Fight\Common\Domain\Messaging\Command\Command;

/**
 * Class AccountInvitationRecovery
 */
final readonly class AccountInvitationRecovery
{
    public const string PERMISSION = 'MANAGE_USER_INVITATIONS';

    /**
     * Constructs AccountInvitationRecovery
     *
     * @phpstan-param Closure(UserId): bool $lockUserForWrite
     */
    public function __construct(
        private AccountAuthAttempts $accountAuthAttempts,
        private UserRepository $userRepository,
        private QueryBus $queryBus,
        private GuardedAccountCommit $commit,
        private CommandBus $commands,
        private Closure $lockUserForWrite
    ) {
    }

    /**
     * Executes recovery for ordinary invitations and keeps marked bootstrap recovery on local Console
     *
     * @phpstan-param 'retry'|'resend'|'email' $recoveryOperation
     */
    public function execute(
        AuthenticatedUserPrincipal $principal,
        UserId $invitedUserId,
        string $recoveryOperation,
        Command $recoveryCommand
    ): void {
        if ($this->userRepository->getById($invitedUserId) === null || $this->isBootstrap($invitedUserId)) {
            throw new PermissionDenied();
        }

        $this->accountAuthAttempts->checkInvitationRecovery(
            $principal->getUserId(),
            $invitedUserId,
            $recoveryOperation
        );
        try {
            if ($recoveryCommand instanceof CorrectPendingInvitation) {
                $this->commands->execute($recoveryCommand);

                return;
            }

            $this->commit->dispatch(function () use ($invitedUserId): void {
                if (!($this->lockUserForWrite)($invitedUserId) || $this->isBootstrap($invitedUserId)) {
                    throw new PermissionDenied();
                }
            }, fn() => $this->commands->execute($recoveryCommand));
        } catch (EventDispatchFailed) {
            throw new ServiceUnavailable();
        } catch (ResourceNotFound) {
            throw new StateConflict();
        }
    }

    /**
     * Reads the latest generation, repeating the check under the target User lock before mutation
     */
    private function isBootstrap(UserId $invitedUserId): bool
    {
        $invitationDeliveryStatus = $this->queryBus->fetch(new FindInvitationDeliveryStatus($invitedUserId));

        return $invitationDeliveryStatus instanceof InvitationDeliveryStatusView
            && $invitationDeliveryStatus->isBootstrap();
    }
}
