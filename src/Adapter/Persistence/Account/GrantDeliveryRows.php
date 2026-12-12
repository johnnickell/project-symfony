<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Account;

use Doctrine\ORM\QueryBuilder;

/**
 * Class GrantDeliveryRows
 *
 * Reads bounded work identities without claiming them or loading credential material.
 *
 * @phpstan-type WorkRow array{
 *     user_id: string, delivery_id: string, work_at: string, revision: int|numeric-string, status: string
 * }
 */
final readonly class GrantDeliveryRows
{
    /**
     * Constructs GrantDeliveryRows
     */
    public function __construct(private AccountRows $rows)
    {
    }

    /**
     * Reads due work with the repository's live User eligibility rules
     *
     * @phpstan-param class-string<GrantRecord> $record
     *
     * @return list<WorkRow>
     */
    public function due(string $record, string $now, int $limit, string $eligibility): array
    {
        $query = $this->recoverable($record)
            ->innerJoin(UserRecord::class, 'u', 'ON', 'u.id = r.userId')
            ->andWhere('r.expiresAt > :at AND CANONICAL_EMAIL(u.email) = r.email')
            ->andWhere($eligibility)
            ->andWhere("((r.status = 'claimed' AND r.leaseUntil <= :at)
                OR (r.status <> 'claimed' AND r.dueAt <= :at))");

        return $this->work(
            $query,
            "CASE WHEN r.status = 'claimed' THEN r.leaseUntil ELSE r.dueAt END",
            $now,
            $limit
        );
    }

    /**
     * Reads expired work for the current unconsumed generation
     *
     * @phpstan-param class-string<GrantRecord> $record
     *
     * @return list<WorkRow>
     */
    public function expired(string $record, string $now, int $limit): array
    {
        return $this->work($this->recoverable($record)->andWhere('r.expiresAt <= :at'), 'r.expiresAt', $now, $limit);
    }

    /**
     * Builds the query for the latest generation with recoverable delivery state
     *
     * @phpstan-param class-string<GrantRecord> $record
     */
    private function recoverable(string $record): QueryBuilder
    {
        return $this->rows->query($record)->where(<<<DQL
            r.consumedAt IS NULL AND r.revokedAt IS NULL AND r.ciphertext IS NOT NULL
            AND r.status IN ('pending', 'retry_pending', 'claimed')
            AND NOT EXISTS (SELECT newer.generation FROM $record newer
                            WHERE newer.userId = r.userId AND newer.generation > r.generation)
            DQL);
    }

    /**
     * Projects and orders the bounded work identities before returning them to the scheduler
     *
     * @return list<WorkRow>
     */
    private function work(QueryBuilder $query, string $workAt, string $now, int $limit): array
    {
        /** @var list<WorkRow> $rows */
        $rows = $query->select(
            'r.userId AS user_id',
            'r.deliveryId AS delivery_id',
            "$workAt AS work_at",
            'r.revision AS revision',
            'r.status AS status'
        )->setParameter('at', $now)->orderBy('work_at')->addOrderBy('r.deliveryId')->setMaxResults($limit)
            ->getQuery()->getScalarResult();

        return $rows;
    }
}
