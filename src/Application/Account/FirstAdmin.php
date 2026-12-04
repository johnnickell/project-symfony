<?php

declare(strict_types=1);

namespace App\Application\Account;

use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationGrantRepository;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationOrigin;
use Fight\AccessControl\Domain\AccessControl\Audit\SystemId;
use Fight\AccessControl\Domain\AccessControl\Role\Role;
use Fight\AccessControl\Domain\AccessControl\Role\RoleId;
use Fight\AccessControl\Domain\AccessControl\User\Command\AssignRoleToUser;
use Fight\AccessControl\Domain\AccessControl\User\Command\InvitePendingUser;
use Fight\AccessControl\Domain\AccessControl\User\UserRepository;
use Fight\AccessControl\Domain\AccessControl\User\UserState;
use Fight\Common\Application\Messaging\Command\CommandBus;
use Fight\Common\Domain\Messaging\Command\CommandMessage;
use Fight\Common\Domain\Messaging\Meta;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use LogicException;

/**
 * Class FirstAdmin
 *
 * Completes an authorized invitation across the package's independent commits
 */
final readonly class FirstAdmin
{
    /**
     * Constructs FirstAdmin
     */
    public function __construct(
        private FirstAdminProgress $progress,
        private HumanAccountPolicy $policy,
        private UserRepository $users,
        private ActivationGrantRepository $grants,
        private CommandBus $commands,
        private Clock $clock
    ) {
    }

    /**
     * Processes the operator-authorized invitation and verifies its privileged assignment
     */
    public function invite(EmailAddress $email): void
    {
        $actor = SystemId::generate();
        $at = $this->clock->now();
        $superAdminId = RoleId::fromString(HumanAccountPolicy::ROLE_IDS[Role::SUPER_ADMIN_NAME]);
        $reservation = $this->progress->reserve($email, function () use ($email, $actor, $at, $superAdminId): void {
            if (
                $this->users->getByEmail($email) !== null
                || $this->users->hasRoleAssignment($superAdminId)
            ) {
                throw new LogicException('Bootstrap requires an unclaimed identity and no existing administrator.');
            }

            $this->policy->initialize($at, $actor);
        });
        if ($reservation->complete) {
            return;
        }

        $role = $this->policy->superAdmin();
        if ($this->users->getById($reservation->userId) === null) {
            $this->commands->dispatch(new CommandMessage(
                $reservation->invite,
                $at,
                new InvitePendingUser($actor, $reservation->userId, $email),
                Meta::create()
            ));
        }

        $user = $this->users->getById($reservation->userId);
        $grant = $this->grants->getLatestByUserId($reservation->userId);
        if (
            $user === null || $user->getState() !== UserState::PENDING_ACTIVATION
            || $user->getEmail()->canonical() !== $email->canonical()
            || $grant === null || $grant->getOrigin() !== ActivationOrigin::PRIVATE_INVITATION
            || !$this->progress->invited($reservation, $grant)
        ) {
            throw new LogicException('Reserved bootstrap invitation is not confirmed.');
        }

        if (!$user->hasRole($role->getId())) {
            if ($user->getAuthorizationAssignmentRevision() !== 0 || $user->getRoleIds() !== []) {
                throw new LogicException('Reserved bootstrap identity has unexpected assignments.');
            }

            $this->commands->dispatch(new CommandMessage(
                $reservation->assign,
                $at,
                new AssignRoleToUser($actor, $reservation->userId, $role->getId()),
                Meta::create()
            ));
        }

        $this->progress->complete($reservation, $role);
    }
}
