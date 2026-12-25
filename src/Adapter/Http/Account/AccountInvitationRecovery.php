<?php

declare(strict_types=1);

namespace App\Adapter\Http\Account;

use App\Adapter\Http\Security\Account\AccountAuthAttempts;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Query\FindInvitationDeliveryStatus;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Query\InvitationDeliveryStatusView;
use Fight\AccessControl\Domain\AccessControl\Authorization\AuthenticatedUserPrincipal;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\AccessControl\Domain\AccessControl\User\UserRepository;
use Fight\Common\Application\Error\Exception\PermissionDenied;
use Fight\Common\Application\Error\Exception\ResourceNotFound;
use Fight\Common\Application\Error\Exception\ServiceUnavailable;
use Fight\Common\Application\Error\Exception\StateConflict;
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
     */
    public function __construct(
        private AccountAuthAttempts $accountAuthAttempts,
        private UserRepository $userRepository,
        private QueryBus $queryBus,
        private AccountAdministrationCommit $accountAdministrationCommit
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
            $this->accountAdministrationCommit->execute(
                $principal,
                self::PERMISSION,
                $recoveryCommand,
                function () use ($invitedUserId): void {
                    if (
                        !$this->accountAdministrationCommit->lockUser($invitedUserId)
                        || $this->isBootstrap($invitedUserId)
                    ) {
                        throw new PermissionDenied();
                    }
                }
            );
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
