<?php

declare(strict_types=1);

namespace App\Adapter\Http\Account;

use App\Adapter\Persistence\Access\GuardedAccountCommit;
use App\Adapter\Security\Access\AccountAuthAttempts;
use Closure;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Command\ResendInvitationDelivery;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Command\RetryInvitationDelivery;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Query\FindInvitationDeliveryStatus;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Query\InvitationDeliveryStatusView;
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

/**
 * Class AccountInvitationRecovery
 */
final readonly class AccountInvitationRecovery
{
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
        private CommandBus $commandBus,
        private Closure $lockUserForWrite
    ) {
    }

    /**
     * Executes recovery for ordinary invitations and keeps marked bootstrap recovery on local Console
     */
    public function execute(
        UserId $actor,
        RetryInvitationDelivery | ResendInvitationDelivery | CorrectPendingInvitation $recoveryCommand
    ): void {
        $invitedUserId = $recoveryCommand->getUserId();
        if ($this->userRepository->getById($invitedUserId) === null || $this->isBootstrap($invitedUserId)) {
            throw new PermissionDenied();
        }

        $operation = match (true) {
            $recoveryCommand instanceof RetryInvitationDelivery => 'retry',
            $recoveryCommand instanceof ResendInvitationDelivery => 'resend',
            default => 'email',
        };
        $this->accountAuthAttempts->checkInvitationRecovery($actor, $invitedUserId, $operation);
        try {
            if ($recoveryCommand instanceof CorrectPendingInvitation) {
                $this->commandBus->execute($recoveryCommand);

                return;
            }

            $this->commit->dispatch(function () use ($invitedUserId): void {
                if (!($this->lockUserForWrite)($invitedUserId) || $this->isBootstrap($invitedUserId)) {
                    throw new PermissionDenied();
                }
            }, fn() => $this->commandBus->execute($recoveryCommand));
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
