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
        private QueryBus $queries,
        private AccountAdministrationCommit $commit
    ) {
    }

    /**
     * Executes recovery for ordinary invitations and keeps marked bootstrap recovery on local Console
     *
     * @phpstan-param 'retry'|'resend'|'email' $operation
     */
    public function execute(
        AuthenticatedUserPrincipal $principal,
        UserId $target,
        string $operation,
        Command $command
    ): void {
        if ($this->users->getById($target) === null || $this->isBootstrap($target)) {
            throw new PermissionDenied();
        }

        $this->attempts->checkInvitationRecovery($principal->getUserId(), $target, $operation);
        try {
            $this->commit->execute($principal, self::PERMISSION, $command, function () use ($target): void {
                if (!$this->commit->lockUser($target) || $this->isBootstrap($target)) {
                    throw new PermissionDenied();
                }
            });
        } catch (EventDispatchFailed) {
            throw new ServiceUnavailable();
        } catch (ResourceNotFound) {
            throw new StateConflict();
        }
    }

    /**
     * Reads the latest generation, repeating the check under the target User lock before mutation
     */
    private function isBootstrap(UserId $target): bool
    {
        $status = $this->queries->fetch(new FindInvitationDeliveryStatus($target));

        return $status instanceof InvitationDeliveryStatusView && $status->isBootstrap();
    }
}
