<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Account;

use Doctrine\ORM\EntityManagerInterface;

/**
 * Class AccountRows
 *
 * Reads fresh scalar projections of the XML records, never identity-map snapshots.
 */
final readonly class AccountRows
{
    /**
     * Constructs AccountRows
     */
    public function __construct(private EntityManagerInterface $manager)
    {
    }

    /**
     * Reads the mapped columns without coercing the values before domain reconstruction
     *
     * @param class-string $record
     * @param string $condition
     * @param string|list<string> $value
     *
     * @return list<array<string, mixed>>
     */
    public function fetch(string $record, string $condition, string|array $value): array
    {
        $metadata = $this->manager->getClassMetadata($record);
        $columns = array_map(
            static fn(string $field): string => 'r.'.$field.' AS '.$metadata->getColumnName($field),
            $metadata->getFieldNames()
        );
        $dql = 'SELECT '.implode(', ', $columns).' FROM '.$record.' r WHERE '.$condition.' ORDER BY r.id';
        $query = $this->manager->createQuery($dql)->setParameter('value', $value);

        /** @var list<array<string, mixed>> $rows */
        $rows = $query->getScalarResult();

        return $rows;
    }

    /**
     * Executes a fenced catalog mutation immediately, preserving in-transaction visibility
     *
     * @param string $dql
     * @param array<string, int|string> $parameters
     */
    public function mutate(string $dql, array $parameters): void
    {
        $this->manager->createQuery($dql)->setParameters($parameters)->execute();
    }
}
