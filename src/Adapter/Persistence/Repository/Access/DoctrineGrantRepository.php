<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Repository\Access;

use App\Adapter\Persistence\Access\UserRecord;
use App\Adapter\Persistence\Repository\BaseRepository;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationDelivery;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationGrant;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\PasswordResetDelivery;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\PasswordResetGrant;
use Fight\AccessControl\Domain\AccessControl\User\User;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use LogicException;

/**
 * Class DoctrineGrantRepository
 *
 * Shares only the account grant-generation and delivery persistence used by both grant repositories.
 *
 * @template T of ActivationGrant|PasswordResetGrant
 * @phpstan-type WorkRow array{
 *     user_id: string, delivery_id: string, work_at: string, revision: int|numeric-string, status: string
 * }
 */
abstract readonly class DoctrineGrantRepository extends BaseRepository
{
    /**
     * Constructs DoctrineGrantRepository
     *
     * @phpstan-param class-string<T> $grantClass
     * @phpstan-param class-string<ActivationDelivery|PasswordResetDelivery> $deliveryClass
     */
    protected function __construct(
        EntityManagerInterface $entityManager,
        private string $grantClass,
        private string $deliveryClass
    ) {
        parent::__construct($entityManager, $grantClass);
    }

    /**
     * Acquires the User lock before the grant lock, on the same connection as the caller
     */
    protected function lockUser(UserId $id): ?User
    {
        if (!$this->connection()->isTransactionActive()) {
            throw new LogicException('Grant writes require the owning account transaction.');
        }

        return DoctrineUserRepository::lockAuthority($this->manager, $id);
    }

    /**
     * Reads the package grant and its delivery, detaching both so repeated reads observe current storage
     *
     * @return T|null
     */
    protected function findGrant(
        string $condition,
        string $key,
        bool $latest = false,
        bool $forUpdate = false
    ): ActivationGrant|PasswordResetGrant|null {
        $builder = $this->createQueryBuilder()->select('r', 'd')->innerJoin('r.delivery', 'd')
            ->where($condition)->setParameter('value', $key)->setMaxResults(1);
        if ($latest) {
            $builder->addSelect('GRANT_GENERATION(r.id) AS HIDDEN generation')->orderBy('generation', 'DESC');
        }

        $query = $builder->getQuery();
        if ($forUpdate) {
            $query->setLockMode(LockMode::PESSIMISTIC_WRITE);
        }

        /** @var T|null $hydratedGrant */
        $hydratedGrant = $query->getOneOrNullResult();
        if ($hydratedGrant !== null) {
            $this->manager->detach($hydratedGrant->getDelivery());
            $this->manager->detach($hydratedGrant);
        }

        return $hydratedGrant;
    }

    /**
     * Reads due work with the repository's current User eligibility rules
     *
     * @return list<WorkRow>
     */
    protected function due(string $now, int $limit, string $eligibility): array
    {
        $query = $this->recoverable()
            ->innerJoin(UserRecord::class, 'u', 'ON', 'u.id = r.userId')
            ->andWhere('r.expiresAt > :at AND LOWER(u.email) = d.email')
            ->andWhere($eligibility)
            ->andWhere("((d.status = 'claimed' AND d.leaseUntil <= :at)
                OR (d.status <> 'claimed' AND d.dueAt <= :at))");

        return $this->work($query, "CASE WHEN d.status = 'claimed' THEN d.leaseUntil ELSE d.dueAt END", $now, $limit);
    }

    /**
     * Reads expired work even if the User is no longer eligible
     *
     * @return list<WorkRow>
     */
    protected function expired(string $now, int $limit): array
    {
        return $this->work($this->recoverable()->andWhere('r.expiresAt <= :at'), 'r.expiresAt', $now, $limit);
    }

    /**
     * Writes both parts of the mapped generation in a savepoint
     *
     * @param array<string, int|string|null> $state
     */
    protected function saveGeneration(array $state): bool
    {
        $this->connection()->transactional(function () use ($state): void {
            $this->updateGeneration($state);
        });

        return true;
    }

    /**
     * Leaves the predecessor intact on a collision even if the caller commits
     *
     * @param array<string, int|string|null> $state
     * @param array<string, int|string|null> $successor
     */
    protected function replaceAndAppend(array $state, array $successor, bool $requireUnexpired = false): bool
    {
        try {
            return $this->connection()->transactional(function () use ($state, $successor, $requireUnexpired): bool {
                if (!$this->updateGeneration($state, $requireUnexpired)) {
                    return false;
                }

                $this->insert($successor);

                return true;
            });
        } catch (UniqueConstraintViolationException) {
            return false;
        }
    }

    /**
     * Returns false immediately for colliding first or subsequent issuances
     *
     * @param array<string, int|string|null> $state
     */
    protected function appendGeneration(array $state): bool
    {
        try {
            $this->connection()->transactional(fn () => $this->insert($state));
        } catch (UniqueConstraintViolationException) {
            return false;
        }

        return true;
    }

    /**
     * Uses only the latest issued generation with work the scheduler can still recover
     */
    private function recoverable(): QueryBuilder
    {
        return $this->createQueryBuilder()->innerJoin('r.delivery', 'd')->where(<<<DQL
            r.consumedAt IS NULL AND r.revokedAt IS NULL AND d.encryptedMaterial IS NOT NULL
            AND d.status IN ('pending', 'retry_pending', 'claimed')
            AND NOT EXISTS (SELECT newer.id FROM {$this->grantClass} newer WHERE newer.userId = r.userId
                            AND GRANT_GENERATION(newer.id) > GRANT_GENERATION(r.id))
            DQL);
    }

    /**
     * Projects only bounded work identities, never credentials or addresses
     *
     * @return list<WorkRow>
     */
    private function work(QueryBuilder $query, string $workAt, string $now, int $limit): array
    {
        /** @var list<WorkRow> $rows */
        $rows = $query->select(
            'r.userId AS user_id',
            'd.id AS delivery_id',
            "$workAt AS work_at",
            'r.revision AS revision',
            'd.status AS status'
        )->setParameter('at', $now)
            ->orderBy('work_at')->addOrderBy('d.id')->setMaxResults($limit)->getQuery()->getScalarResult();

        return $rows;
    }

    /**
     * Updates mutable state after the User and current grant are locked and the transition validated
     *
     * @param array<string, int|string|null> $state
     */
    private function updateGeneration(array $state, bool $requireUnexpired = false): bool
    {
        if (!$this->updateDelivery($state, $requireUnexpired)) {
            return false;
        }

        $this->manager->createQuery(<<<DQL
            UPDATE {$this->grantClass} r SET r.revision = :revision, r.consumedAt = :consumed_at,
                r.revokedAt = :revoked_at WHERE r.id = :id
            DQL)->setParameters(array_intersect_key($state, array_flip([
            'revision', 'consumed_at', 'revoked_at', 'id'
        ])))->execute();

        return true;
    }

    /**
     * Clears delivery material before terminalizing authority, as required by the database check constraint
     *
     * @param array<string, int|string|null> $state
     */
    private function updateDelivery(array $state, bool $requireUnexpired): bool
    {
        $parameters = array_intersect_key($state, array_flip([
            'ciphertext', 'due_at', 'status', 'claim_token', 'claimed_at', 'lease_until', 'attempt_count',
            'last_attempt_at', 'last_outcome_at', 'last_failure', 'delivery_id'
        ]));
        if ($requireUnexpired) {
            $table = $this->manager->getClassMetadata($this->deliveryClass)->getTableName();
            $changed = $this->connection()->executeStatement(<<<SQL
                UPDATE $table SET ciphertext = :ciphertext, due_at = :due_at,
                    status = :status, claim_token = :claim_token, claimed_at = :claimed_at, lease_until = :lease_until,
                    attempt_count = :attempt_count, last_attempt_at = :last_attempt_at,
                    last_outcome_at = :last_outcome_at, last_failure = :last_failure
                WHERE delivery_id = :delivery_id AND expires_at > (clock_timestamp() AT TIME ZONE 'UTC')
                SQL, $parameters);

            return (int) $changed === 1;
        }

        $this->manager->createQuery(<<<DQL
            UPDATE {$this->deliveryClass} d SET d.encryptedMaterial = :ciphertext, d.dueAt = :due_at,
                d.status = :status, d.claimToken = :claim_token, d.claimedAt = :claimed_at, d.leaseUntil = :lease_until,
                d.attemptCount = :attempt_count, d.lastAttemptAt = :last_attempt_at, d.lastOutcomeAt = :last_outcome_at,
                d.lastFailure = :last_failure WHERE d.id = :delivery_id
            DQL)->setParameters($parameters)->execute();

        return true;
    }

    /**
     * Executes the one acceptance-time INSERT: ORM persist would defer a collision to the caller's flush
     *
     * @param array<string, int|string|null> $state
     */
    private function insert(array $state): void
    {
        $table = $this->manager->getClassMetadata($this->grantClass)->getTableName();
        $this->connection()->insert($table, $state);
    }

    /**
     * Uses the ORM's own transaction connection
     */
    private function connection(): Connection
    {
        return $this->manager->getConnection();
    }
}
