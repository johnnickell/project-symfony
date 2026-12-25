<?php

declare(strict_types=1);

namespace App\Adapter\Http\Account;

use App\Adapter\Http\Security\Account\ProtectedAccountAccess;
use App\Adapter\Persistence\Access\AccountCatalogWriteLock;
use App\Adapter\Persistence\Access\GuardedAccountCommit;
use App\Application\Account\ManagedAccountPolicy;
use Closure;
use Doctrine\DBAL\Connection;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationOrigin;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Query\FindInvitationDeliveryStatus;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Query\InvitationDeliveryStatusView;
use Fight\AccessControl\Domain\AccessControl\Audit\AuditAction;
use Fight\AccessControl\Domain\AccessControl\Authorization\AuthenticatedUserPrincipal;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionId;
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
 * Class AccountInvitationIssuer
 *
 * Composes two independent package commits and inspects the exact persisted results
 *
 * @phpstan-type IssuanceData array{
 *     user_id: ?string, assignment: 'unknown'|'unconfirmed'|'confirmed', audit: 'unconfirmed'|'confirmed',
 *     delivery: ?array{user_id: string, status: string, expires_at: string, activation_delivery_id: string,
 *         origin: 'private_invitation'|'registration'}
 * }
 */
final readonly class AccountInvitationIssuer
{
    /**
     * Constructs AccountInvitationIssuer
     *
     * @phpstan-param Closure(UserId): bool $lockUserForWrite
     * @phpstan-param Closure(RefreshSessionId): bool $lockRefreshSessionForWrite
     */
    public function __construct(
        private Connection $connection,
        private Closure $lockUserForWrite,
        private Closure $lockRefreshSessionForWrite,
        private GuardedAccountCommit $guardedAccountCommit,
        private ManagedAccountPolicy $managedAccountPolicy,
        private ProtectedAccountAccess $protectedAccountAccess,
        private UserRepository $userRepository,
        private RoleRepository $roleRepository,
        private CommandBus $commandBus,
        private QueryBus $queryBus,
        private Clock $clock
    ) {
    }

    /**
     * Issues a pending account, then separately assigns only the selected managed role
     *
     * @return array{complete: bool, data: IssuanceData}
     */
    public function issue(AuthenticatedUserPrincipal $principal, EmailAddress $emailAddress, bool $elevated): array
    {
        try {
            $managedRole = match ($elevated) {
                true => $this->managedAccountPolicy->superAdmin(),
                false => $this->managedAccountPolicy->ordinaryMember()
            };
        } catch (LogicException) {
            throw new StateConflict();
        }

        $actorUserId = $principal->getUserId();
        $invitedUserId = UserId::generate();
        $assignmentMessageId = MessageId::generate();
        $assignmentDispatched = false;
        try {
            $this->guardedAccountCommit->dispatch(
                fn() => $this->fence($principal, $elevated, $managedRole, $invitedUserId, $emailAddress, false),
                fn() => $this->commandBus->execute(new InvitePendingUser($actorUserId, $invitedUserId, $emailAddress))
            );
            $invitationDispatched = true;
        } catch (AuthenticationRequired | PermissionDenied | StateConflict $failure) {
            throw $failure;
        } catch (Throwable) {
            $invitationDispatched = false;
        }

        if ($invitationDispatched) {
            try {
                $this->guardedAccountCommit->dispatch(
                    fn() => $this->fence($principal, $elevated, $managedRole, $invitedUserId, $emailAddress, true),
                    fn() => $this->commandBus->dispatch(new CommandMessage(
                        $assignmentMessageId,
                        $this->clock->now(),
                        new AssignRoleToUser($actorUserId, $invitedUserId, $managedRole->getId()),
                        Meta::create()
                    ))
                );
                $assignmentDispatched = true;
            } catch (Throwable) {
                // A notification failure can follow a durable commit. Inspect; never issue or assign again here.
            }
        }

        $data = $this->inspect($actorUserId, $invitedUserId, $emailAddress, $managedRole, $assignmentMessageId);

        return [
            'complete' => $assignmentDispatched && $data['audit'] === 'confirmed' && $data['delivery'] !== null,
            'data'     => $data
        ];
    }

    /**
     * Checks fresh authority and intended write under catalog, User and session locks
     */
    private function fence(
        AuthenticatedUserPrincipal $principal,
        bool $elevated,
        Role $managedRole,
        UserId $invitedUserId,
        EmailAddress $emailAddress,
        bool $assigning
    ): void {
        AccountCatalogWriteLock::lock($this->connection);
        $actorLocked = ($this->lockUserForWrite)($principal->getUserId());
        $sessionLocked = ($this->lockRefreshSessionForWrite)($principal->getRefreshSessionId());
        if (!$actorLocked || !$sessionLocked) {
            throw new AuthenticationRequired();
        }

        $currentPrincipal = $this->protectedAccountAccess->requirePermission('INVITE_USERS');
        if (
            !$currentPrincipal->getUserId()->equals($principal->getUserId())
            || !$currentPrincipal->getRefreshSessionId()->equals($principal->getRefreshSessionId())
        ) {
            throw new PermissionDenied();
        }

        if ($elevated) {
            $this->protectedAccountAccess->requirePermission('ASSIGN_SUPER_ADMIN');
        }

        if (!$this->roleRepository->validateCurrent($managedRole)) {
            throw new StateConflict();
        }

        if (!$assigning) {
            if ($this->userRepository->getByEmail($emailAddress) !== null) {
                throw new StateConflict();
            }

            return;
        }

        $invitedUserLocked = ($this->lockUserForWrite)($invitedUserId);
        $pendingUser = $invitedUserLocked ? $this->pendingTarget($invitedUserId, $emailAddress) : null;
        if (
            $pendingUser === null || $pendingUser->getRoleIds() !== []
            || $pendingUser->getAuthorizationAssignmentRevision() !== 0
        ) {
            throw new StateConflict();
        }
    }

    /**
     * Returns only safe evidence for the generated identity, never an existing email owner
     *
     * @return IssuanceData
     */
    private function inspect(
        UserId $actorUserId,
        UserId $invitedUserId,
        EmailAddress $emailAddress,
        Role $managedRole,
        MessageId $assignmentMessageId
    ): array {
        $data = ['user_id' => null, 'assignment' => 'unknown', 'audit' => 'unconfirmed', 'delivery' => null];
        try {
            $this->protectedAccountAccess->requirePermission('INVITE_USERS');
            $pendingUser = $this->pendingTarget($invitedUserId, $emailAddress);
            if ($pendingUser === null) {
                return $data;
            }

            $data['user_id'] = $invitedUserId->toString();
            $roleMemberships = $pendingUser->getRoleIds();
            $roleAssignmentConfirmed = count($roleMemberships) === 1
                && $roleMemberships[0]->equals($managedRole->getId());
            $data['assignment'] = $roleAssignmentConfirmed ? 'confirmed' : 'unconfirmed';
            $invitationDeliveryStatus = $this->queryBus->fetch(new FindInvitationDeliveryStatus($invitedUserId));
            if (
                $invitationDeliveryStatus instanceof InvitationDeliveryStatusView
                && $invitationDeliveryStatus->getUserId()->equals($invitedUserId)
                && $invitationDeliveryStatus->getOrigin() === ActivationOrigin::PRIVATE_INVITATION
            ) {
                $data['delivery'] = $invitationDeliveryStatus->toArray();
            }

            if (
                $roleAssignmentConfirmed
                && $this->hasAssignmentAudit($actorUserId, $invitedUserId, $managedRole, $assignmentMessageId)
            ) {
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
    private function pendingTarget(UserId $userId, EmailAddress $emailAddress): ?User
    {
        $pendingUser = $this->userRepository->getById($userId);

        return $pendingUser?->getState() === UserState::PENDING_ACTIVATION && $pendingUser->getId()->equals($userId)
            && $pendingUser->getEmail()->canonical() === $emailAddress->canonical() ? $pendingUser : null;
    }

    /**
     * Checks exact atomic package evidence without returning audit records or reasons
     */
    private function hasAssignmentAudit(
        UserId $actorUserId,
        UserId $invitedUserId,
        Role $managedRole,
        MessageId $assignmentMessageId
    ): bool {
        $expectedAuditEvidence = json_encode([
            'actor'       => ['kind' => 'user', 'id' => $actorUserId->toString()],
            'subject'     => ['kind' => 'user', 'id' => $invitedUserId->toString()],
            'action'      => AuditAction::USER_ROLE_ASSIGNED->value,
            'correlation' => ['message_id' => $assignmentMessageId->toString()],
            'facts'       => [
                'role_id'                 => $managedRole->getId()->toString(),
                'role_reference_revision' => $managedRole->getRevision()->toString()
            ]
        ], JSON_THROW_ON_ERROR);

        return $this->connection->fetchOne(
            'SELECT 1 FROM audit_records WHERE evidence @> CAST(? AS JSONB) LIMIT 1',
            [$expectedAuditEvidence]
        ) !== false;
    }
}
