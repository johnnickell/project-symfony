<?php

declare(strict_types=1);

namespace App\Adapter\Http\Account;

use App\Adapter\Http\Security\Account\ProtectedAccountAccess;
use App\Adapter\Persistence\Account\DbalCatalog;
use App\Adapter\Persistence\Account\GuardedAccountCommit;
use App\Application\Account\HumanAccountPolicy;
use Doctrine\DBAL\Connection;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationOrigin;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Query\FindInvitationDeliveryStatus;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Query\InvitationDeliveryStatusView;
use Fight\AccessControl\Domain\AccessControl\Audit\AuditAction;
use Fight\AccessControl\Domain\AccessControl\Authorization\AuthenticatedUserPrincipal;
use Fight\AccessControl\Domain\AccessControl\Role\Role;
use Fight\AccessControl\Domain\AccessControl\Role\RoleRepository;
use Fight\AccessControl\Domain\AccessControl\User\Command\AssignRoleToUser;
use Fight\AccessControl\Domain\AccessControl\User\Command\InvitePendingUser;
use Fight\AccessControl\Domain\AccessControl\User\User;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\AccessControl\Domain\AccessControl\User\UserRepository;
use Fight\AccessControl\Domain\AccessControl\User\UserState;
use Fight\Common\Application\Error\Exception\AuthenticationRequired;
use Fight\Common\Application\Error\Exception\PermissionDenied;
use Fight\Common\Application\Error\Exception\StateConflict;
use Fight\Common\Application\Messaging\Command\CommandBus;
use Fight\Common\Application\Messaging\Query\QueryBus;
use Fight\Common\Domain\Messaging\Command\CommandMessage;
use Fight\Common\Domain\Messaging\MessageId;
use Fight\Common\Domain\Messaging\Meta;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use LogicException;
use Throwable;

/**
 * Class InvitationIssuance
 *
 * Composes two independent package commits and inspects the exact persisted results
 *
 * @phpstan-type IssuanceData array{
 *     user_id: ?string, assignment: 'unknown'|'unconfirmed'|'confirmed', audit: 'unconfirmed'|'confirmed',
 *     delivery: ?array{user_id: string, status: string, expires_at: string, activation_delivery_id: string,
 *         origin: 'private_invitation'|'registration'}
 * }
 */
final readonly class InvitationIssuance
{
    /**
     * Constructs InvitationIssuance
     */
    public function __construct(
        private Connection $connection,
        private GuardedAccountCommit $commit,
        private HumanAccountPolicy $policy,
        private ProtectedAccountAccess $access,
        private UserRepository $users,
        private RoleRepository $roles,
        private CommandBus $commands,
        private QueryBus $queries,
        private Clock $clock
    ) {
    }

    /**
     * Issues a pending account, then separately assigns only the selected managed role
     *
     * @return array{complete: bool, data: IssuanceData}
     */
    public function issue(AuthenticatedUserPrincipal $principal, EmailAddress $email, bool $elevated): array
    {
        try {
            $role = $elevated ? $this->policy->superAdmin() : $this->policy->ordinaryMember();
        } catch (LogicException) {
            throw new StateConflict();
        }

        $actor = $principal->getUserId();
        $target = UserId::generate();
        $assignment = MessageId::generate();
        $assigned = false;
        try {
            $this->commit->dispatch(
                fn() => $this->fence($principal, $elevated, $role, $target, $email, false),
                fn() => $this->commands->execute(new InvitePendingUser($actor, $target, $email))
            );
            $invited = true;
        } catch (AuthenticationRequired | PermissionDenied | StateConflict $failure) {
            throw $failure;
        } catch (Throwable) {
            $invited = false;
        }

        if ($invited) {
            try {
                $this->commit->dispatch(
                    fn() => $this->fence($principal, $elevated, $role, $target, $email, true),
                    fn() => $this->commands->dispatch(new CommandMessage(
                        $assignment,
                        $this->clock->now(),
                        new AssignRoleToUser($actor, $target, $role->getId()),
                        Meta::create()
                    ))
                );
                $assigned = true;
            } catch (Throwable) {
                // A notification failure can follow a durable commit. Inspect; never issue or assign again here.
            }
        }

        $data = $this->inspect($actor, $target, $email, $role, $assignment);

        return [
            'complete' => $assigned && $data['audit'] === 'confirmed' && $data['delivery'] !== null,
            'data'     => $data
        ];
    }

    /**
     * Checks fresh authority and intended write under catalog, User and session locks
     */
    private function fence(
        AuthenticatedUserPrincipal $principal,
        bool $elevated,
        Role $role,
        UserId $target,
        EmailAddress $email,
        bool $assigning
    ): void {
        DbalCatalog::lock($this->connection);
        $actor = $principal->getUserId()->toString();
        $session = $principal->getRefreshSessionId()->toString();
        $lockedActor = $this->connection->fetchOne('SELECT id FROM account_user WHERE id = ? FOR UPDATE', [$actor]);
        $lockedSession = $this->connection->fetchOne(
            'SELECT id FROM account_refresh_session WHERE id = ? FOR UPDATE',
            [$session]
        );
        if ($lockedActor === false || $lockedSession === false) {
            throw new AuthenticationRequired();
        }

        $current = $this->access->requirePermission('INVITE_USERS');
        if (
            !$current->getUserId()->equals($principal->getUserId())
            || !$current->getRefreshSessionId()->equals($principal->getRefreshSessionId())
        ) {
            throw new PermissionDenied();
        }

        if ($elevated) {
            $this->access->requirePermission('ASSIGN_SUPER_ADMIN');
        }

        if (!$this->roles->validateCurrent($role)) {
            throw new StateConflict();
        }

        if (!$assigning) {
            $reserved = $this->connection->fetchOne(
                'SELECT 1 FROM account_first_admin WHERE id = 1 AND completed = FALSE AND email = ?',
                [$email->canonical()]
            );
            if ($reserved !== false || $this->users->getByEmail($email) !== null) {
                throw new StateConflict();
            }

            return;
        }

        $locked = $this->connection->fetchOne(
            'SELECT id FROM account_user WHERE id = ? FOR UPDATE',
            [$target->toString()]
        );
        $user = $locked === false ? null : $this->pendingTarget($target, $email);
        if ($user === null || $user->getRoleIds() !== [] || $user->getAuthorizationAssignmentRevision() !== 0) {
            throw new StateConflict();
        }
    }

    /**
     * Returns only safe evidence for the generated identity, never an existing email owner
     *
     * @return IssuanceData
     */
    private function inspect(UserId $actor, UserId $target, EmailAddress $email, Role $role, MessageId $id): array
    {
        $data = ['user_id' => null, 'assignment' => 'unknown', 'audit' => 'unconfirmed', 'delivery' => null];
        try {
            $this->access->requirePermission('INVITE_USERS');
            $user = $this->pendingTarget($target, $email);
            if ($user === null) {
                return $data;
            }

            $data['user_id'] = $target->toString();
            $memberships = $user->getRoleIds();
            $member = count($memberships) === 1 && $memberships[0]->equals($role->getId());
            $data['assignment'] = $member ? 'confirmed' : 'unconfirmed';
            $status = $this->queries->fetch(new FindInvitationDeliveryStatus($target));
            if (
                $status instanceof InvitationDeliveryStatusView && $status->getUserId()->equals($target)
                && $status->getOrigin() === ActivationOrigin::PRIVATE_INVITATION
            ) {
                $data['delivery'] = $status->toArray();
            }

            if ($member && $this->hasAssignmentAudit($actor, $target, $role, $id)) {
                $data['audit'] = 'confirmed';
            }
        } catch (Throwable) {
            // Preserve only facts already inspected; diagnostic failures never enter the public response.
        }

        return $data;
    }

    /**
     * Finds only the pending identity created for this request
     */
    private function pendingTarget(UserId $id, EmailAddress $email): ?User
    {
        $user = $this->users->getById($id);

        return $user?->getState() === UserState::PENDING_ACTIVATION && $user->getId()->equals($id)
            && $user->getEmail()->canonical() === $email->canonical() ? $user : null;
    }

    /**
     * Checks exact atomic package evidence without returning audit records or reasons
     */
    private function hasAssignmentAudit(UserId $actor, UserId $target, Role $role, MessageId $id): bool
    {
        $expected = json_encode([
            'actor'       => ['kind' => 'user', 'id' => $actor->toString()],
            'subject'     => ['kind' => 'user', 'id' => $target->toString()],
            'action'      => AuditAction::USER_ROLE_ASSIGNED->value,
            'correlation' => ['message_id' => $id->toString()],
            'facts'       => [
                'role_id'                 => $role->getId()->toString(),
                'role_reference_revision' => $role->getRevision()->toString()
            ]
        ], JSON_THROW_ON_ERROR);

        return $this->connection->fetchOne(
            'SELECT 1 FROM account_audit WHERE JSON_CONTAINS(evidence, CAST(? AS JSON)) LIMIT 1',
            [$expected]
        ) !== false;
    }
}
