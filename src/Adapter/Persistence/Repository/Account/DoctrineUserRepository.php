<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Repository\Account;

use App\Adapter\Persistence\Account\EmailClaimRecord;
use App\Adapter\Persistence\Account\StoredUser;
use App\Adapter\Persistence\Account\UserRecord;
use App\Adapter\Persistence\Repository\BaseRepository;
use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Fight\AccessControl\Application\AccessControl\PasswordResetGrant\Service\PasswordResetRevocationService;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSession;
use Fight\AccessControl\Domain\AccessControl\Role\Role;
use Fight\AccessControl\Domain\AccessControl\Role\RoleId;
use Fight\AccessControl\Domain\AccessControl\Role\RoleRepository;
use Fight\AccessControl\Domain\AccessControl\User\Exception\DuplicateEmailException;
use Fight\AccessControl\Domain\AccessControl\User\PasswordHash;
use Fight\AccessControl\Domain\AccessControl\User\User;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\AccessControl\Domain\AccessControl\User\UserRepository;
use Fight\AccessControl\Domain\AccessControl\User\UserState;
use Fight\Common\Domain\Exception\DomainException;
use Fight\Common\Domain\Repository\Pagination;
use Fight\Common\Domain\Repository\ResultSet;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use LogicException;

/**
 * Class DoctrineUserRepository
 *
 * Serializes identity changes on the User row before taking any grant or session lock.
 *
 * @phpstan-import-type UserRow from StoredUser
 */
final readonly class DoctrineUserRepository extends BaseRepository implements UserRepository
{
    /**
     * Constructs DoctrineUserRepository
     */
    public function __construct(
        private Connection $connection,
        private DoctrineRefreshSessionRepository $sessions,
        private RoleRepository $roles,
        private PasswordResetRevocationService $passwordResets,
        EntityManagerInterface $manager
    ) {
        parent::__construct($manager, UserRecord::class);
    }

    /**
     * Reads the same assignments for Role removal without a circular repository dependency
     */
    public static function roleIsAssigned(Connection $connection, RoleId $roleId): bool
    {
        return $connection->fetchOne(
            'SELECT 1 FROM account_user WHERE JSON_CONTAINS(role_ids, JSON_QUOTE(?)) LIMIT 1',
            [$roleId->toString()]
        ) !== false;
    }

    /**
     * Reads complete User authority under the shared User lock without depending on grant services
     */
    public static function lockAuthority(EntityManagerInterface $manager, UserId $id): ?User
    {
        $metadata = $manager->getClassMetadata(UserRecord::class);
        $columns = array_map(
            static fn(string $field): string => 'r.'.$field.' AS '.$metadata->getColumnName($field),
            $metadata->getFieldNames()
        );
        $row = $manager->createQueryBuilder()->select(...$columns)->from(UserRecord::class, 'r')
            ->where('r.id = :value')->setParameter('value', $id->toString())
            ->getQuery()->setLockMode(LockMode::PESSIMISTIC_WRITE)->getScalarResult()[0] ?? null;

        return $row === null ? null : self::hydrate($row);
    }

    /**
     * Acquires a lock on the User identity inside the owning transaction
     */
    public function lock(UserId $id): bool
    {
        return $this->lockId($id->toString());
    }

    /**
     * @inheritDoc
     */
    public function hasRoleAssignment(RoleId $roleId): bool
    {
        return self::roleIsAssigned($this->connection, $roleId);
    }

    /**
     * @inheritDoc
     */
    public function getByEmail(EmailAddress $email): ?User
    {
        $query = $this->createQueryBuilder()
            ->innerJoin(EmailClaimRecord::class, 'c', 'ON', 'r.id = c.userId')
            ->where('c.email = :email')->setParameter('email', $email->canonical());
        $row = $this->project($query)[0] ?? null;
        $user = $row === null ? null : self::hydrate($row);

        // A reservation blocks new claims, but does not grant lookup or authentication by that address.
        return $user?->getEmail()->canonical() === $email->canonical() ? $user : null;
    }

    /**
     * @inheritDoc
     */
    public function getById(UserId $id): ?User
    {
        $row = $this->fetch('r.id = :value', $id->toString())[0] ?? null;

        return $row === null ? null : self::hydrate($row);
    }

    /**
     * @inheritDoc
     */
    public function validateRecoveryAuthority(User $expected): bool
    {
        $current = $this->lockExpected($expected);

        return $current?->getState() === UserState::ACTIVE && $current->getPasswordHash() instanceof PasswordHash;
    }

    /**
     * @inheritDoc
     */
    public function replaceAuthenticationAuthority(User $expected, User $replacement): bool
    {
        return $this->writeAuthenticationAuthority($expected, $replacement, null);
    }

    /**
     * @inheritDoc
     */
    public function replaceAuthenticationAuthorityAndAddRefreshSession(
        User $expected,
        User $replacement,
        RefreshSession $refreshSession
    ): bool {
        if (
            !$refreshSession->getUserId()->equals($replacement->getId())
            || $refreshSession->getAuthenticationVersion() !== $replacement->getAuthenticationVersion()
            || $refreshSession->getRevision() !== 0
            || $refreshSession->isRevoked()
        ) {
            return false;
        }

        return $this->writeAuthenticationAuthority($expected, $replacement, $refreshSession);
    }

    /**
     * @inheritDoc
     */
    public function validateRoleAssignmentReference(RoleId $roleId): bool
    {
        $this->requireTransaction();
        $role = $this->roles->getById($roleId);

        return $role !== null && $role->getId()->equals($roleId) && $this->roles->validateCurrent($role);
    }

    /**
     * @inheritDoc
     */
    public function replaceRoleAssignments(User $expected, User $replacement): bool
    {
        $before = StoredUser::state($expected);
        $after = StoredUser::state($replacement);
        $assignment = array_flip(['role_ids', 'assignment_revision', 'updated_at']);
        $revision = $expected->getAuthorizationAssignmentRevision();
        if (
            $before['role_ids'] === $after['role_ids']
            || $revision === PHP_INT_MAX || $replacement->getAuthorizationAssignmentRevision() !== $revision + 1
            || array_diff_key($before, $assignment) !== array_diff_key($after, $assignment)
        ) {
            return false;
        }

        // Share the catalog-first order with registration, then compare the complete locked User.
        $ids = array_unique([...StoredUser::roleIds($expected), ...StoredUser::roleIds($replacement)]);
        sort($ids, SORT_STRING);
        if (!$this->fenceRoles($ids) || $this->lockExpected($expected) === null) {
            return false;
        }

        $this->save($replacement);

        return true;
    }

    /**
     * @inheritDoc
     */
    public function replaceEmailChangeReservation(User $expected, User $replacement): bool
    {
        return $this->transition($expected, $replacement, static function (User $next) use ($replacement): void {
            $destination = $replacement->getPendingEmailChange();
            if ($destination === null) {
                $next->expireEmailChange($replacement->getUpdatedAt());
            } else {
                $next->requestEmailChange($destination, $replacement->getUpdatedAt());
            }
        });
    }

    /**
     * @inheritDoc
     */
    public function replaceEmailChangeConfirmation(User $expected, User $replacement): bool
    {
        return $this->transition($expected, $replacement, static function (User $next) use ($replacement): void {
            $next->confirmEmailChange($replacement->getUpdatedAt());
        }, cancelReset: true);
    }

    /**
     * @inheritDoc
     */
    public function replacePendingInvitationEmail(User $expected, User $replacement): bool
    {
        return $this->transition($expected, $replacement, static function (User $next) use ($replacement): void {
            $next->correctPendingInvitationEmail($replacement->getEmail(), $replacement->getUpdatedAt());
        });
    }

    /**
     * @inheritDoc
     */
    public function replacePendingRegistration(User $expected, User $replacement): bool
    {
        return $this->transition($expected, $replacement, static function (User $next) use ($replacement): void {
            $next->recoverPendingRegistrationEmail($replacement->getEmail(), $replacement->getUpdatedAt());
        });
    }

    /**
     * @inheritDoc
     */
    public function replaceLifecycleState(User $expected, User $replacement): bool
    {
        return $this->transition($expected, $replacement, static function (User $next) use ($replacement): void {
            $at = $replacement->getUpdatedAt();
            $target = $replacement->getState();
            $restoring = $next->getState() === UserState::DELETED;
            match ($target) {
                UserState::DISABLED           => $next->disable($at),
                UserState::DELETED            => $next->delete($at),
                UserState::PENDING_ACTIVATION => $next->restore($target, $at),
                UserState::ACTIVE             => $restoring ? $next->restore($target, $at) : $next->enable($at)
            };
        }, cancelReset: true);
    }

    /**
     * @inheritDoc
     */
    public function getAll(Pagination $pagination): ResultSet
    {
        return $this->catalogPage($pagination, User::class, self::hydrate(...));
    }

    /**
     * @inheritDoc
     */
    public function add(User $user): void
    {
        $this->requireTransaction();
        if (!$this->fenceRoles(StoredUser::roleIds($user))) {
            throw new DomainException('The initial Role assignments are no longer authoritative.');
        }

        $this->insert($user);
    }

    /**
     * @inheritDoc
     */
    public function addWithRoleAssignments(User $user, array $expectedRoles): bool
    {
        $this->requireTransaction();
        $ids = array_map(static fn(Role $role): string => $role->getId()->toString(), $expectedRoles);
        sort($ids, SORT_STRING);
        if (
            $ids === [] || $ids !== StoredUser::roleIds($user) || $user->getState() !== UserState::PENDING_ACTIVATION
            || $user->getPasswordHash() !== null || $user->getPendingEmailChange() !== null
        ) {
            return false;
        }

        usort($expectedRoles, static fn(Role $a, Role $b): int =>
            strcmp($a->getId()->toString(), $b->getId()->toString()));
        $names = [];
        foreach ($expectedRoles as $role) {
            $name = $role->getName()->toString();
            if (isset($names[$name]) || !$this->roles->validateCurrent($role)) {
                return false;
            }

            $names[$name] = true;
        }

        $this->insert($user);

        return true;
    }

    /**
     * Reconstitutes the User from its mapped scalar projection
     *
     * @param array<string, mixed> $row
     */
    private static function hydrate(array $row): User
    {
        /** @var UserRow $row */
        return StoredUser::fromRow($row);
    }

    /**
     * Validates and saves one authority successor, optionally with its first session
     */
    private function writeAuthenticationAuthority(User $expected, User $replacement, ?RefreshSession $session): bool
    {
        return $this->transition($expected, $replacement, static function (User $next) use ($replacement): void {
            $hash = $replacement->getPasswordHash();
            if ($hash === null) {
                throw new DomainException('Authentication authority requires a password hash.');
            }

            $at = $replacement->getUpdatedAt();
            if ($next->getState() === UserState::PENDING_ACTIVATION) {
                $next->activate($hash, $at);
            } elseif ($next->getAuthenticationVersion() !== $replacement->getAuthenticationVersion()) {
                $next->changePassword($hash, $at);
            } else {
                $refreshed = $next->getPasswordHash()?->toString() !== $hash->toString()
                    || $next->getUpdatedAt() != $at;
                $next->recordSuccessfulLogin($at, $refreshed ? $hash : null);
            }
        }, $expected->getAuthenticationVersion() !== $replacement->getAuthenticationVersion(), $session);
    }

    /**
     * Validates the public transition against locked state before persisting any effects
     *
     * @phpstan-param Closure(User): void $advance
     */
    private function transition(
        User $expected,
        User $replacement,
        Closure $advance,
        bool $cancelReset = false,
        ?RefreshSession $session = null
    ): bool {
        $current = $this->lockExpected($expected);
        if ($current === null) {
            return false;
        }

        $next = clone $current;
        try {
            $advance($next);
        } catch (DomainException) {
            return false;
        }

        if (StoredUser::state($next) !== StoredUser::state($replacement)) {
            return false;
        }

        // Reserved identity exists before its invitation; completion is monotonic and never rolled back after commit.
        if (
            $current->getState() === UserState::PENDING_ACTIVATION && $next->getState() === UserState::ACTIVE
            && $this->connection->fetchOne(
                'SELECT 1 FROM account_first_admin WHERE id = 1 AND user_id = ? AND completed = FALSE',
                [$current->getId()->toString()]
            ) !== false
        ) {
            return false;
        }

        // A savepoint also protects callers that handle a losing email or digest claim and continue.
        try {
            $this->connection->transactional(function () use ($current, $next, $cancelReset, $session): void {
                $oldClaims = StoredUser::emailClaims($current);
                $newClaims = StoredUser::emailClaims($next);
                $this->claimEmails($next, array_diff($newClaims, $oldClaims));
                if ($cancelReset) {
                    $this->passwordResets->revokeFor($next->getId(), $next->getUpdatedAt());
                }

                if (StoredUser::state($current) !== StoredUser::state($next)) {
                    $this->save($next);
                }

                foreach (array_diff($oldClaims, $newClaims) as $email) {
                    $this->manager->createQuery(
                        'DELETE FROM '.EmailClaimRecord::class.' c WHERE c.email = :email AND c.userId = :owner'
                    )->setParameters(['email' => $email, 'owner' => $next->getId()->toString()])->execute();
                }

                if ($session !== null) {
                    $this->sessions->addStartedSession($session);
                }
            });
        } catch (DuplicateEmailException | UniqueConstraintViolationException) {
            return false;
        }

        return true;
    }

    /**
     * Inserts the identity and all its claims as one operation
     */
    private function insert(User $user): void
    {
        $this->connection->transactional(function () use ($user): void {
            $this->connection->insert('account_user', StoredUser::state($user));
            $this->claimEmails($user, StoredUser::emailClaims($user));
        });
    }

    /**
     * Inserts available emails into the shared canonical/reservation index
     *
     * @phpstan-param array<int, string> $emails
     */
    private function claimEmails(User $user, array $emails): void
    {
        try {
            foreach ($emails as $email) {
                $this->connection->insert('account_user_email_claim', [
                    'email'   => $email,
                    'user_id' => $user->getId()->toString()
                ]);
            }
        } catch (UniqueConstraintViolationException) {
            throw new DuplicateEmailException('The email is already claimed.');
        }
    }

    /**
     * Validates role references in stable ID order through commit
     *
     * @phpstan-param list<string> $ids
     */
    private function fenceRoles(array $ids): bool
    {
        return array_all($ids, fn(string $id): bool => $this->validateRoleAssignmentReference(RoleId::fromString($id)));
    }

    /**
     * Validates every stored authority field under the User lock
     */
    private function lockExpected(User $expected): ?User
    {
        $this->requireTransaction();
        $current = self::lockAuthority($this->manager, $expected->getId());

        return $current !== null && StoredUser::state($current) === StoredUser::state($expected) ? $current : null;
    }

    /**
     * Writes the replacement under the already-held User lock
     */
    private function save(User $replacement): void
    {
        $record = UserRecord::class;
        $this->manager->createQuery(<<<DQL
            UPDATE $record r SET r.email = :email, r.pendingEmail = :pending_email, r.state = :state,
                r.passwordHash = :password_hash, r.authenticationVersion = :authentication_version,
                r.authRevision = :auth_revision, r.canonicalRevision = :canonical_revision,
                r.reservationRevision = :reservation_revision, r.assignmentRevision = :assignment_revision,
                r.roleIds = :role_ids, r.createdAt = :created_at, r.updatedAt = :updated_at WHERE r.id = :id
            DQL)->setParameters(StoredUser::state($replacement))->execute();
    }

    /**
     * Requires an enclosing account transaction for fenced operations
     */
    private function requireTransaction(): void
    {
        if (!$this->connection->isTransactionActive()) {
            throw new LogicException('User writes require the owning account transaction.');
        }
    }
}
