<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Repository\Account;

use App\Adapter\Persistence\Account\StoredPasswordResetGrant;
use App\Adapter\Persistence\Account\StoredUser;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;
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
 * Class DbalPasswordResetGrantRepository
 *
 * Fences each reset generation and its delivery on the account User row through commit.
 *
 * @phpstan-import-type UserRow from StoredUser
 * @phpstan-import-type GrantRow from StoredPasswordResetGrant
 * @phpstan-type WorkRow array{
 *     user_id: string, delivery_id: string, work_at: string, revision: int|numeric-string, status: string
 * }
 */
final readonly class DbalPasswordResetGrantRepository implements PasswordResetGrantRepository
{
    private const string RECOVERABLE = <<<'SQL'
        g.consumed_at IS NULL AND g.revoked_at IS NULL AND g.ciphertext IS NOT NULL
        AND g.status IN ('pending', 'retry_pending', 'claimed')
        AND NOT EXISTS (SELECT 1 FROM account_password_reset newer
                        WHERE newer.user_id = g.user_id AND newer.generation > g.generation)
        SQL;

    /**
     * Constructs DbalPasswordResetGrantRepository
     */
    public function __construct(private Connection $connection)
    {
    }

    /**
     * @inheritDoc
     */
    public function findDue(DateTimeImmutable $at, int $limit): array
    {
        if ($limit < 1) {
            throw new DomainException('The due work limit must be positive.');
        }

        $now = StoredPasswordResetGrant::stamp($at);
        $eligibleAt = "CASE WHEN g.status = 'claimed' THEN g.lease_until ELSE g.due_at END";
        $recoverable = self::RECOVERABLE;
        // The released EmailAddress validates ASCII and compares the lowercase form byte-for-byte.
        /** @var list<WorkRow> $rows */
        $rows = $this->connection->fetchAllAssociative(<<<SQL
            SELECT g.user_id, g.delivery_id, $eligibleAt AS work_at, g.revision, g.status
            FROM account_password_reset g JOIN account_user u ON u.id = g.user_id
            WHERE $recoverable AND g.expires_at > ? AND $eligibleAt <= ?
              AND u.state = 'active' AND u.password_hash IS NOT NULL
              AND CAST(LOWER(CONVERT(u.email USING ascii)) AS BINARY) = g.email
              AND u.authentication_version = g.authentication_version AND u.canonical_revision = g.canonical_revision
            ORDER BY work_at, g.delivery_id LIMIT ?
            SQL, [$now, $now, $limit], [2 => ParameterType::INTEGER]);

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

        $recoverable = self::RECOVERABLE;
        /** @var list<WorkRow> $rows */
        $rows = $this->connection->fetchAllAssociative(<<<SQL
            SELECT g.user_id, g.delivery_id, g.expires_at AS work_at, g.revision, g.status
            FROM account_password_reset g WHERE $recoverable AND g.expires_at <= ?
            ORDER BY work_at, g.delivery_id LIMIT ?
            SQL, [StoredPasswordResetGrant::stamp($at), $limit], [1 => ParameterType::INTEGER]);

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
        return $this->find('SELECT * FROM account_password_reset WHERE id = ?', $passwordResetGrantId->toString());
    }

    /**
     * @inheritDoc
     */
    public function getByDeliveryId(PasswordResetDeliveryId $passwordResetDeliveryId): ?PasswordResetGrant
    {
        return $this->find(
            'SELECT * FROM account_password_reset WHERE delivery_id = ?',
            $passwordResetDeliveryId->toString()
        );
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

        /** @var UserRow|false $row */
        $row = $this->connection->fetchAssociative(
            'SELECT * FROM account_user WHERE id = ? FOR UPDATE',
            [$id->toString()]
        );

        return $row === false ? null : StoredUser::fromRow($row);
    }

    /**
     * Reads the latest generation; writers must already hold the User lock
     */
    private function findLatest(UserId $id, bool $forUpdate = false): ?PasswordResetGrant
    {
        $suffix = $forUpdate ? ' FOR UPDATE' : '';

        return $this->find(
            'SELECT * FROM account_password_reset WHERE user_id = ? ORDER BY generation DESC LIMIT 1'.$suffix,
            $id->toString()
        );
    }

    /**
     * Maps a complete stored generation, including terminal history
     */
    private function find(string $sql, string $key): ?PasswordResetGrant
    {
        /** @var GrantRow|false $row */
        $row = $this->connection->fetchAssociative($sql, [$key]);

        return $row === false ? null : StoredPasswordResetGrant::fromRow($row);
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
        unset($state['id'], $state['user_id'], $state['delivery_id'], $state['credential_hash']);
        $this->connection->update('account_password_reset', $state, ['id' => $grant->getId()->toString()]);
    }
}
