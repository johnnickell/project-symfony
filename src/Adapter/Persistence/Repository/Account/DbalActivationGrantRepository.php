<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Repository\Account;

use App\Adapter\Persistence\Account\StoredActivationGrant;
use App\Adapter\Persistence\Account\StoredUser;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationDeliveryId;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationGrant;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationGrantId;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationGrantRepository;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Exception\ActivationDeliveryNotRetryableException;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\CredentialDeliveryStatus;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\DueCredentialDelivery;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\Exception\CredentialDeliveryTransitionException;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\ExpiredCredentialDelivery;
use Fight\AccessControl\Domain\AccessControl\User\User;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\AccessControl\Domain\AccessControl\User\UserState;
use Fight\Common\Domain\Exception\DomainException;
use LogicException;

/**
 * Class DbalActivationGrantRepository
 *
 * Fences every activation and delivery generation write on the account User row through commit.
 *
 * @phpstan-import-type UserRow from StoredUser
 * @phpstan-import-type GrantRow from StoredActivationGrant
 * @phpstan-type WorkRow array{
 *     user_id: string, delivery_id: string, work_at: string, revision: int|numeric-string, status: string
 * }
 */
final readonly class DbalActivationGrantRepository implements ActivationGrantRepository
{
    private const string RECOVERABLE = <<<'SQL'
        g.consumed_at IS NULL AND g.revoked_at IS NULL AND g.ciphertext IS NOT NULL
        AND g.status IN ('pending', 'retry_pending', 'claimed')
        AND NOT EXISTS (SELECT 1 FROM account_activation newer
                        WHERE newer.user_id = g.user_id AND newer.generation > g.generation)
        SQL;

    /**
     * Constructs DbalActivationGrantRepository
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

        $now = StoredActivationGrant::stamp($at);
        $eligibleAt = "CASE WHEN g.status = 'claimed' THEN g.lease_until ELSE g.due_at END";
        $recoverable = self::RECOVERABLE;
        /** @var list<WorkRow> $rows */
        $rows = $this->connection->fetchAllAssociative(<<<SQL
            SELECT g.user_id, g.delivery_id, $eligibleAt AS work_at, g.revision, g.status
            FROM account_activation g JOIN account_user u ON u.id = g.user_id
            WHERE $recoverable AND g.expires_at > ? AND $eligibleAt <= ?
              AND u.state = 'pending_activation'
              AND CAST(LOWER(CONVERT(u.email USING ascii)) AS BINARY) = g.email
            ORDER BY work_at, g.delivery_id LIMIT ?
            SQL, [$now, $now, $limit], [2 => ParameterType::INTEGER]);

        return array_map(static fn(array $row): DueCredentialDelivery => new DueCredentialDelivery(
            'activation',
            ActivationDeliveryId::fromString($row['delivery_id']),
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
            FROM account_activation g WHERE $recoverable AND g.expires_at <= ?
            ORDER BY work_at, g.delivery_id LIMIT ?
            SQL, [StoredActivationGrant::stamp($at), $limit], [1 => ParameterType::INTEGER]);

        return array_map(static fn(array $row): ExpiredCredentialDelivery => new ExpiredCredentialDelivery(
            'activation',
            ActivationDeliveryId::fromString($row['delivery_id']),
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
    public function getById(ActivationGrantId $activationGrantId): ?ActivationGrant
    {
        return $this->find('SELECT * FROM account_activation WHERE id = ?', $activationGrantId->toString());
    }

    /**
     * @inheritDoc
     */
    public function getByDeliveryId(ActivationDeliveryId $activationDeliveryId): ?ActivationGrant
    {
        return $this->find('SELECT * FROM account_activation WHERE delivery_id = ?', $activationDeliveryId->toString());
    }

    /**
     * @inheritDoc
     */
    public function getLatestByUserId(UserId $userId): ?ActivationGrant
    {
        return $this->findLatest($userId);
    }

    /**
     * @inheritDoc
     */
    public function add(ActivationGrant $activationGrant): bool
    {
        $user = $this->lockUser($activationGrant->getUserId());

        return $user !== null && self::isPristineFor($activationGrant, $user)
            && $this->findLatest($user->getId(), forUpdate: true) === null && $this->insert($activationGrant);
    }

    /**
     * @inheritDoc
     */
    public function addSuccessor(ActivationGrant $successor): bool
    {
        $user = $this->lockUser($successor->getUserId());
        if ($user === null || !self::isPristineFor($successor, $user)) {
            return false;
        }

        $current = $this->findLatest($user->getId(), forUpdate: true);

        return $current !== null && self::terminal($current) && $this->insert($successor);
    }

    /**
     * @inheritDoc
     */
    public function replace(ActivationGrant $predecessor, ActivationGrant $replacement): bool
    {
        $user = $this->lockUser($predecessor->getUserId());
        if ($user === null) {
            return false;
        }

        $current = $this->findLatest($user->getId(), forUpdate: true);
        if (
            $current === null || !StoredActivationGrant::matches($current, $predecessor)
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
        ActivationGrant $predecessor,
        ActivationGrant $terminalPredecessor,
        ActivationGrant $successor
    ): bool {
        $user = $this->lockUser($predecessor->getUserId());
        if ($user === null || !self::isPristineFor($successor, $user)) {
            return false;
        }

        $current = $this->findLatest($user->getId(), forUpdate: true);
        if (
            $current === null || !StoredActivationGrant::matches($current, $predecessor)
            || !self::terminal($terminalPredecessor) || !self::isSuccessor($user, $current, $terminalPredecessor)
        ) {
            return false;
        }

        try {
            // Keep the predecessor unchanged on a successor collision even if the caller commits.
            $this->connection->transactional(function () use ($terminalPredecessor, $successor): void {
                $this->save($terminalPredecessor);
                $this->connection->insert('account_activation', StoredActivationGrant::state($successor));
            });
        } catch (UniqueConstraintViolationException) {
            return false;
        }

        return true;
    }

    /**
     * Validates a proposed next revision by replaying a public aggregate transition
     */
    private static function isSuccessor(User $user, ActivationGrant $current, ActivationGrant $next): bool
    {
        if (
            !$current->isIssued() || $current->getRevision() === PHP_INT_MAX
            || $next->getRevision() !== $current->getRevision() + 1
        ) {
            return false;
        }

        $revokedAt = $next->getRevokedAt();
        if ($revokedAt !== null) {
            return StoredActivationGrant::matches($current->revoke($revokedAt), $next);
        }

        $consumedAt = $next->getConsumedAt();
        if ($consumedAt !== null) {
            return self::isAuthorized($current, $user) && $current->isUsableAt($consumedAt)
                && StoredActivationGrant::matches($current->consume($consumedAt), $next);
        }

        $delivery = $next->getDelivery();
        $status = $delivery->getStatus();
        if (
            $status === CredentialDeliveryStatus::EXPIRED
            && StoredActivationGrant::matches($current->expireDeliveryAt($current->getExpiresAt()), $next)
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
                    && StoredActivationGrant::matches($current->claimDelivery($token, $at, $lease), $next);
            }

            if ($status === CredentialDeliveryStatus::PENDING) {
                return StoredActivationGrant::matches($current->requestDeliveryRetry(), $next);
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
                    $failure === null ? null : $current->failDelivery($token, $at, $failure),
                CredentialDeliveryStatus::INVALIDATED => null
            };

            return $replayed !== null && StoredActivationGrant::matches($replayed, $next);
        } catch (CredentialDeliveryTransitionException | ActivationDeliveryNotRetryableException) {
            return false;
        }
    }

    /**
     * Requires current pending authority for the canonical delivery address
     */
    private static function isAuthorized(ActivationGrant $grant, User $user): bool
    {
        return $grant->ownsDelivery($grant->getDelivery()->getId(), $user->getId())
            && $user->getState() === UserState::PENDING_ACTIVATION
            && $grant->getDelivery()->getEmail()->canonical() === $user->getEmail()->canonical();
    }

    /**
     * Validates initial state before inserting any generation
     */
    private static function isPristineFor(ActivationGrant $grant, User $user): bool
    {
        return $grant->isIssued() && $grant->getRevision() === 0 && self::isAuthorized($grant, $user)
            && $grant->getDelivery()->isPristine()
            && preg_match('/\A[0-9a-f]{64}\z/', $grant->getCredentialHash()) === 1;
    }

    /**
     * Requires terminal authority without recoverable material
     */
    private static function terminal(ActivationGrant $grant): bool
    {
        return !$grant->isIssued() && !$grant->getDelivery()->hasRecoverableMaterial();
    }

    /**
     * Acquires the User lock used by account changes before any grant lock
     */
    private function lockUser(UserId $id): ?User
    {
        if (!$this->connection->isTransactionActive()) {
            throw new LogicException('Activation grant writes require the owning account transaction.');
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
    private function findLatest(UserId $id, bool $forUpdate = false): ?ActivationGrant
    {
        $suffix = $forUpdate ? ' FOR UPDATE' : '';

        return $this->find(
            'SELECT * FROM account_activation WHERE user_id = ? ORDER BY generation DESC LIMIT 1'.$suffix,
            $id->toString()
        );
    }

    /**
     * Maps a complete stored generation, including terminal history
     */
    private function find(string $sql, string $key): ?ActivationGrant
    {
        /** @var GrantRow|false $row */
        $row = $this->connection->fetchAssociative($sql, [$key]);

        return $row === false ? null : StoredActivationGrant::fromRow($row);
    }

    /**
     * Inserts one generation without reusing a historical identity or digest
     */
    private function insert(ActivationGrant $grant): bool
    {
        try {
            $this->connection->insert('account_activation', StoredActivationGrant::state($grant));
        } catch (UniqueConstraintViolationException) {
            return false;
        }

        return true;
    }

    /**
     * Writes mutable state under the owning User and grant locks
     */
    private function save(ActivationGrant $grant): void
    {
        $state = StoredActivationGrant::state($grant);
        unset($state['id'], $state['user_id'], $state['delivery_id'], $state['credential_hash'], $state['origin']);
        $this->connection->update('account_activation', $state, ['id' => $grant->getId()->toString()]);
    }
}
