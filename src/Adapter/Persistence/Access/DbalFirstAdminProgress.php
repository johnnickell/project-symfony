<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Access;

use App\Application\Account\FirstAdminProgress;
use App\Application\Account\FirstAdminReservation;
use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationGrant;
use Fight\AccessControl\Domain\AccessControl\Audit\AuditAction;
use Fight\AccessControl\Domain\AccessControl\Audit\SystemId;
use Fight\AccessControl\Domain\AccessControl\Role\Role;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\AccessControl\Domain\AccessControl\User\UserRepository;
use Fight\AccessControl\Domain\AccessControl\User\UserState;
use Fight\Common\Domain\Messaging\MessageId;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use LogicException;

/**
 * Class DbalFirstAdminProgress
 *
 * Serializes first-admin reservation and correlates the package's committed outcomes
 */
final readonly class DbalFirstAdminProgress implements FirstAdminProgress
{
    /**
     * Constructs DbalFirstAdminProgress
     */
    public function __construct(private Connection $connection, private UserRepository $users)
    {
    }

    /**
     * Identifies the pending reservation that only bootstrap may manage
     */
    public function isPending(UserId $id): bool
    {
        return $this->connection->fetchOne(
            'SELECT 1 FROM first_admin_bootstraps WHERE id = 1 AND user_id = ? AND completed = FALSE',
            [$id->toString()]
        ) !== false;
    }

    /**
     * @inheritDoc
     */
    public function reserve(EmailAddress $email, Closure $initialize): FirstAdminReservation
    {
        if ($this->connection->isTransactionActive()) {
            throw new LogicException('First administrator reservation requires an independent commit.');
        }

        return $this->connection->transactional(function () use ($email, $initialize): FirstAdminReservation {
            DbalCatalog::lock($this->connection);
            $row = $this->connection->fetchAssociative('SELECT * FROM first_admin_bootstraps WHERE id = 1');
            if ($row !== false) {
                if ($row['email'] !== $email->canonical()) {
                    throw new LogicException('First administrator is reserved for another identity.');
                }

                /** @var array{user_id: string, invite_message: string, assign_message: string, completed: bool} $row */
                return new FirstAdminReservation(
                    UserId::fromString($row['user_id']),
                    MessageId::fromString($row['invite_message']),
                    MessageId::fromString($row['assign_message']),
                    $row['completed'] === true
                );
            }

            $reservation = new FirstAdminReservation(
                UserId::generate(),
                MessageId::generate(),
                MessageId::generate(),
                false
            );
            $initialize();
            $this->connection->insert('first_admin_bootstraps', [
                'id'             => 1,
                'email'          => $email->canonical(),
                'user_id'        => $reservation->userId->toString(),
                'invite_message' => $reservation->invite->toString(),
                'assign_message' => $reservation->assign->toString()
            ]);

            return $reservation;
        });
    }

    /**
     * @inheritDoc
     */
    public function invited(FirstAdminReservation $reservation, ActivationGrant $grant): bool
    {
        return $this->hasEvidence($reservation->userId, $reservation->invite, AuditAction::USER_INVITED, [
            'grant_after' => [
                'id'          => $grant->getId()->toString(),
                'delivery_id' => $grant->getDelivery()->getId()->toString()
            ]
        ]);
    }

    /**
     * @inheritDoc
     */
    public function complete(FirstAdminReservation $reservation, Role $role): void
    {
        $this->connection->transactional(function () use ($reservation, $role): void {
            DbalCatalog::lock($this->connection);
            $key = [
                'id'             => 1,
                'user_id'        => $reservation->userId->toString(),
                'assign_message' => $reservation->assign->toString()
            ];
            $row = $this->connection->fetchAssociative(
                <<<'SQL'
                SELECT email, completed FROM first_admin_bootstraps
                WHERE id = ? AND user_id = ? AND assign_message = ?
                SQL,
                array_values($key)
            );
            if ($row !== false && $row['completed'] === true) {
                return;
            }

            $current = $this->users->getById($reservation->userId);
            if (
                $row === false || $current === null || $current->getState() !== UserState::PENDING_ACTIVATION
                || $current->getEmail()->canonical() !== $row['email'] || !$current->hasRole($role->getId())
                || !$this->hasEvidence($reservation->userId, $reservation->assign, AuditAction::USER_ROLE_ASSIGNED, [
                    'role_id'                 => $role->getId()->toString(),
                    'role_reference_revision' => $role->getRevision()->toString()
                ])
            ) {
                throw new LogicException('First administrator assignment is not confirmed.');
            }

            $this->connection->update(
                'first_admin_bootstraps',
                ['completed' => true],
                $key,
                ['completed' => ParameterType::BOOLEAN]
            );
        });
    }

    /**
     * Checks a bounded predicate, without returning audit records
     *
     * @phpstan-param array<string, array<string, string>|string> $facts
     */
    private function hasEvidence(UserId $userId, MessageId $id, AuditAction $action, array $facts): bool
    {
        $expected = json_encode([
            'actor'       => ['kind' => 'system', 'id' => SystemId::generate()->toString()],
            'subject'     => ['kind' => 'user', 'id' => $userId->toString()],
            'action'      => $action->value,
            'correlation' => ['message_id' => $id->toString()],
            'facts'       => $facts
        ], JSON_THROW_ON_ERROR);

        return $this->connection->fetchOne(
            'SELECT 1 FROM audit_records WHERE evidence @> CAST(? AS JSONB) LIMIT 1',
            [$expected]
        ) !== false;
    }
}
