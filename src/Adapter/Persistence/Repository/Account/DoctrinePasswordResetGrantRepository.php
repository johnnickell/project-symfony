<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Repository\Account;

use App\Adapter\Persistence\Account\AccountRows;
use App\Adapter\Persistence\Account\GrantDeliveryRows;
use App\Adapter\Persistence\Account\PasswordResetGrantRecord;
use App\Adapter\Persistence\Account\StoredPasswordResetGrant;
use App\Adapter\Persistence\Account\StoredUser;
use App\Adapter\Persistence\Account\UserRecord;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\CredentialDeliveryStatus;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\DueCredentialDelivery;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\Exception\CredentialDeliveryTransitionException;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\ExpiredCredentialDelivery;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\PasswordResetDeliveryId;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\PasswordResetGrant;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\PasswordResetGrantId;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\PasswordResetGrantRepository;
use Fight\AccessControl\Domain\AccessControl\User\User;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Domain\Exception\DomainException;
use LogicException;

/**
 * Class DoctrinePasswordResetGrantRepository
 *
 * Fences each reset generation and its delivery on the account User row through commit.
 *
 * @phpstan-import-type UserRow from StoredUser
 * @phpstan-import-type GrantRow from StoredPasswordResetGrant
 */
final readonly class DoctrinePasswordResetGrantRepository implements PasswordResetGrantRepository
{
    /**
     * Constructs DoctrinePasswordResetGrantRepository
     */
    public function __construct(
        private Connection $connection,
        private AccountRows $rows,
        private GrantDeliveryRows $deliveryRows
    ) {
    }

    /**
     * @inheritDoc
     */
    public function findDue(DateTimeImmutable $at, int $limit): array
    {
        if ($limit < 1) {
            throw new DomainException('The due work limit must be positive.');
        }

        $rows = $this->deliveryRows->due(
            PasswordResetGrantRecord::class,
            StoredPasswordResetGrant::stamp($at),
            $limit,
            "u.state = 'active' AND u.passwordHash IS NOT NULL
                AND u.authenticationVersion = r.authenticationVersion AND u.canonicalRevision = r.canonicalRevision"
        );

        return array_map(static fn(array $row): DueCredentialDelivery => new DueCredentialDelivery(
            'password_reset',
            PasswordResetDeliveryId::fromString($row['delivery_id']),
            UserId::fromString($row['user_id']),
            new DateTimeImmutable($row['work_at'], new DateTimeZone('UTC')),
            (int) $row['revision'],
            CredentialDeliveryStatus::from($row['status'])
        ), $rows);
    }

    /**
     * @inheritDoc
     */
    public function findExpired(DateTimeImmutable $at, int $limit): array
    {
        if ($limit < 1 || $limit > 100) {
            throw new DomainException('The expiry work limit must be between 1 and 100.');
        }

        $rows = $this->deliveryRows->expired(
            PasswordResetGrantRecord::class,
            StoredPasswordResetGrant::stamp($at),
            $limit
        );

        return array_map(static fn(array $row): ExpiredCredentialDelivery => new ExpiredCredentialDelivery(
            'password_reset',
            PasswordResetDeliveryId::fromString($row['delivery_id']),
            UserId::fromString($row['user_id']),
            null,
            new DateTimeImmutable($row['work_at'], new DateTimeZone('UTC')),
            (int) $row['revision'],
            CredentialDeliveryStatus::from($row['status'])
        ), $rows);
    }

    /**
     * @inheritDoc
     */
    public function getById(PasswordResetGrantId $passwordResetGrantId): ?PasswordResetGrant
    {
        return $this->find('r.id = :value', $passwordResetGrantId->toString());
    }

    /**
     * @inheritDoc
     */
    public function getByDeliveryId(PasswordResetDeliveryId $passwordResetDeliveryId): ?PasswordResetGrant
    {
        return $this->find('r.deliveryId = :value', $passwordResetDeliveryId->toString());
    }

    /**
     * @inheritDoc
     */
    public function getLatestByUserId(UserId $userId): ?PasswordResetGrant
    {
        return $this->findLatest($userId);
    }

    /**
     * @inheritDoc
     */
    public function add(PasswordResetGrant $passwordResetGrant): bool
    {
        $user = $this->lockUser($passwordResetGrant->getUserId());

        return $user !== null && self::isPristineFor($passwordResetGrant, $user)
            && $this->findLatest($user->getId(), forUpdate: true) === null && $this->insert($passwordResetGrant);
    }

    /**
     * @inheritDoc
     */
    public function appendAfterTerminal(PasswordResetGrant $terminalPredecessor, PasswordResetGrant $successor): bool
    {
        $user = $this->lockUser($terminalPredecessor->getUserId());
        if ($user === null || !self::isPristineFor($successor, $user)) {
            return false;
        }

        $current = $this->findLatest($user->getId(), forUpdate: true);

        return $current !== null && self::terminal($current) && StoredPasswordResetGrant::matches(
            $current,
            $terminalPredecessor
        ) && $this->insert($successor);
    }

    /**
     * @inheritDoc
     */
    public function replace(PasswordResetGrant $predecessor, PasswordResetGrant $replacement): bool
    {
        $user = $this->lockUser($predecessor->getUserId());
        if ($user === null) {
            return false;
        }

        $current = $this->findLatest($user->getId(), forUpdate: true);
        if (
            $current === null || !StoredPasswordResetGrant::matches($current, $predecessor)
            || !self::isSuccessor($user, $current, $replacement)
        ) {
            return false;
        }

        $this->save($replacement);

        return true;
    }

    /**
     * @inheritDoc
     */
    public function replaceWithSuccessor(
        PasswordResetGrant $predecessor,
        PasswordResetGrant $terminalPredecessor,
        PasswordResetGrant $successor
    ): bool {
        $user = $this->lockUser($predecessor->getUserId());
        if ($user === null || !self::isPristineFor($successor, $user)) {
            return false;
        }

        $current = $this->findLatest($user->getId(), forUpdate: true);
        if (
            $current === null || !StoredPasswordResetGrant::matches($current, $predecessor)
            || !self::terminal($terminalPredecessor) || !self::isSuccessor($user, $current, $terminalPredecessor)
        ) {
            return false;
        }

        try {
            // A colliding successor must not leave the predecessor terminal even if the caller continues.
            $this->connection->transactional(function () use ($terminalPredecessor, $successor): void {
                $this->save($terminalPredecessor);
                $this->connection->insert('account_password_reset', StoredPasswordResetGrant::state($successor));
            });
        } catch (UniqueConstraintViolationException) {
            return false;
        }

        return true;
    }

    /**
     * Validates the proposed public transition by applying it to the persisted predecessor
     */
    private static function isSuccessor(User $user, PasswordResetGrant $current, PasswordResetGrant $next): bool
    {
        if (
            !$current->isIssued() || $current->getRevision() === PHP_INT_MAX
            || $next->getRevision() !== $current->getRevision() + 1
        ) {
            return false;
        }

        if ($next->getRevokedAt() instanceof DateTimeImmutable) {
            return StoredPasswordResetGrant::matches($current->revoke($next->getRevokedAt()), $next);
        }

        $consumedAt = $next->getConsumedAt();
        if ($consumedAt !== null) {
            return self::isAuthorized($current, $user) && $current->isUsableAt($consumedAt)
                && StoredPasswordResetGrant::matches($current->consume($consumedAt), $next);
        }

        $delivery = $next->getDelivery();
        $status = $delivery->getStatus();
        if ($status === CredentialDeliveryStatus::INVALIDATED) {
            return StoredPasswordResetGrant::matches($current->invalidateDelivery(), $next);
        }

        if (
            $status === CredentialDeliveryStatus::EXPIRED
            && StoredPasswordResetGrant::matches($current->expireDeliveryAt($current->getExpiresAt()), $next)
        ) {
            return true;
        }

        if (!self::isAuthorized($current, $user)) {
            return false;
        }

        try {
            if ($status === CredentialDeliveryStatus::CLAIMED) {
                $token = $delivery->getClaimToken();
                $at = $delivery->getClaimedAt();
                $lease = $delivery->getLeaseUntil();

                return $token !== null && $at !== null && $lease !== null
                    && StoredPasswordResetGrant::matches($current->claimDelivery($token, $at, $lease), $next);
            }

            if ($status === CredentialDeliveryStatus::PENDING) {
                return StoredPasswordResetGrant::matches($current->requestDeliveryRetry(), $next);
            }

            $token = $current->getDelivery()->getClaimToken();
            $at = $delivery->getLastOutcomeAt();
            if ($token === null || $at === null) {
                return false;
            }

            $failure = $delivery->getLastFailure();
            $replayed = match ($status) {
                CredentialDeliveryStatus::DELIVERED         => $current->confirmDelivery($token, $at),
                CredentialDeliveryStatus::PERMANENT_FAILURE => $current->failDeliveryPermanently($token, $at),
                CredentialDeliveryStatus::EXPIRED, CredentialDeliveryStatus::RETRY_PENDING =>
                    $failure === null ? null : $current->failDelivery($token, $at, $failure)
            };

            return $replayed !== null && StoredPasswordResetGrant::matches($replayed, $next);
        } catch (CredentialDeliveryTransitionException) {
            return false;
        }
    }

    /**
     * Requires the current eligible identity and both issuing authority counters
     */
    private static function isAuthorized(PasswordResetGrant $grant, User $user): bool
    {
        return $user->getPasswordHash() !== null && $grant->isAuthorizedBy($user);
    }

    /**
     * Validates first-revision state before inserting any new generation
     */
    private static function isPristineFor(PasswordResetGrant $grant, User $user): bool
    {
        return $grant->isIssued() && $grant->getRevision() === 0 && self::isAuthorized($grant, $user)
            && $grant->ownsDelivery($grant->getDelivery()->getId(), $user->getId())
            && $grant->getDelivery()->isPristine();
    }

    /**
     * Requires terminal authority without recoverable material
     */
    private static function terminal(PasswordResetGrant $grant): bool
    {
        return !$grant->isIssued() && !$grant->getDelivery()->hasRecoverableMaterial();
    }

    /**
     * Acquires the User lock used by authentication and lifecycle writes before any grant lock
     */
    private function lockUser(UserId $id): ?User
    {
        if (!$this->connection->isTransactionActive()) {
            throw new LogicException('Reset grant writes require the owning account transaction.');
        }

        /** @var UserRow|null $row */
        $row = $this->rows->fetch(UserRecord::class, 'r.id = :value', $id->toString(), forUpdate: true)[0] ?? null;

        return $row === null ? null : StoredUser::fromRow($row);
    }

    /**
     * Reads the latest generation; writers must already hold the User lock
     */
    private function findLatest(UserId $id, bool $forUpdate = false): ?PasswordResetGrant
    {
        $query = $this->rows->query(PasswordResetGrantRecord::class)->where('r.userId = :value')
            ->setParameter('value', $id->toString())->orderBy('r.generation', 'DESC')->setMaxResults(1);
        /** @var GrantRow|null $row */
        $row = $this->rows->project(PasswordResetGrantRecord::class, $query, $forUpdate)[0] ?? null;

        return $row === null ? null : StoredPasswordResetGrant::fromRow($row);
    }

    /**
     * Maps a complete stored generation, including terminal history
     */
    private function find(string $condition, string $key): ?PasswordResetGrant
    {
        /** @var GrantRow|null $row */
        $row = $this->rows->fetch(PasswordResetGrantRecord::class, $condition, $key)[0] ?? null;

        return $row === null ? null : StoredPasswordResetGrant::fromRow($row);
    }

    /**
     * Inserts one generation without changing an existing identity, delivery or historical digest
     */
    private function insert(PasswordResetGrant $grant): bool
    {
        try {
            $this->connection->insert('account_password_reset', StoredPasswordResetGrant::state($grant));
        } catch (UniqueConstraintViolationException) {
            return false;
        }

        return true;
    }

    /**
     * Writes the validated next revision under the owning User and grant locks
     */
    private function save(PasswordResetGrant $grant): void
    {
        $state = StoredPasswordResetGrant::state($grant);
        unset($state['user_id'], $state['delivery_id'], $state['credential_hash']);
        $record = PasswordResetGrantRecord::class;
        $this->rows->mutate(<<<DQL
            UPDATE $record r SET r.authenticationVersion = :authentication_version,
                r.canonicalRevision = :canonical_revision, r.revision = :revision, r.email = :email,
                r.expiresAt = :expires_at, r.consumedAt = :consumed_at, r.revokedAt = :revoked_at,
                r.ciphertext = :ciphertext, r.dueAt = :due_at, r.status = :status, r.claimToken = :claim_token,
                r.claimedAt = :claimed_at, r.leaseUntil = :lease_until, r.attemptCount = :attempt_count,
                r.lastAttemptAt = :last_attempt_at, r.lastOutcomeAt = :last_outcome_at, r.lastFailure = :last_failure
                WHERE r.id = :id
            DQL, $state);
    }
}
