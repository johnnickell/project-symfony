<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Repository;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Fight\Common\Domain\Collection\ArrayList;
use Fight\Common\Domain\Exception\DomainException;
use Fight\Common\Domain\Repository\Pagination;
use Fight\Common\Domain\Repository\ResultSet;

/**
 * Class BaseRepository
 *
 * Reads fresh scalar projections of the XML records, never identity-map snapshots.
 */
abstract readonly class BaseRepository
{
    /**
     * Constructs BaseRepository
     *
     * @phpstan-param class-string $className
     */
    protected function __construct(
        protected EntityManagerInterface $manager,
        private string $className
    ) {
    }

    /**
     * Reads the mapped columns without coercing the values before domain reconstruction
     *
     * @param string $condition
     * @param string|list<string> $value
     *
     * @return list<array<string, mixed>>
     */
    protected function fetch(string $condition, string|array $value, bool $forUpdate = false): array
    {
        $query = $this->createQueryBuilder()->where($condition)->setParameter('value', $value)->orderBy('r.id');

        return $this->project($query, $forUpdate);
    }

    /**
     * Starts a query over the mapped account record
     */
    protected function createQueryBuilder(): QueryBuilder
    {
        return $this->manager->createQueryBuilder()->from($this->className, 'r');
    }

    /**
     * Acquires a row lock by ID without reading other columns
     */
    protected function lockId(string $id): bool
    {
        $query = $this->createQueryBuilder()->select('r.id')->where('r.id = :id')->setParameter('id', $id)->getQuery();
        $query->setLockMode(LockMode::PESSIMISTIC_WRITE);

        return $query->getScalarResult() !== [];
    }

    /**
     * Reads fresh projections using the existing row serializers' column names
     *
     * @return list<array<string, mixed>>
     */
    protected function project(QueryBuilder $builder, bool $forUpdate = false): array
    {
        $metadata = $this->manager->getClassMetadata($this->className);
        $columns = array_map(
            static fn(string $field): string => 'r.'.$field.' AS '.$metadata->getColumnName($field),
            $metadata->getFieldNames()
        );
        $query = $builder->select(...$columns)->getQuery();
        if ($forUpdate) {
            $query->setLockMode(LockMode::PESSIMISTIC_WRITE);
        }

        /** @var list<array<string, mixed>> $rows */
        $rows = $query->getScalarResult();

        return $rows;
    }

    /**
     * Reads a bounded ordered page and counts the same predicate separately
     *
     * @template T of object
     * @phpstan-param array<string, string> $order
     * @phpstan-param class-string<T> $type
     * @phpstan-param callable(array<string, mixed>): T $hydrate
     *
     * @return ResultSet<T>
     */
    protected function page(
        QueryBuilder $query,
        Pagination $pagination,
        array $order,
        string $type,
        callable $hydrate
    ): ResultSet {
        $total = (int) (clone $query)->select('COUNT(r.id)')->getQuery()->getSingleScalarResult();
        foreach ($order as $field => $direction) {
            $query->addOrderBy('r.'.$field, $direction);
        }

        $query->setFirstResult($pagination->offset())->setMaxResults($pagination->limit());
        $items = ArrayList::of($type);
        foreach ($this->project($query) as $row) {
            $items->add($hydrate($row));
        }

        // The package requires the total to cover at least the records actually returned.
        return ResultSet::strict($pagination->page(), $pagination->perPage(), max($total, $items->count()), $items);
    }

    /**
     * Validates catalog paging and translates wire sort names to mapped fields
     *
     * @template T of object
     * @phpstan-param class-string<T> $type
     * @phpstan-param callable(array<string, mixed>): T $hydrate
     *
     * @return ResultSet<T>
     */
    protected function catalogPage(
        Pagination $pagination,
        string $type,
        callable $hydrate,
        bool $sortByName = false
    ): ResultSet {
        $fields = ['id' => 'id', 'created_at' => 'createdAt'];
        if ($sortByName) {
            $fields['name'] = 'name';
        }

        $order = $pagination->orderings();
        if (count($order) > 1 || array_diff_key($order, $fields) !== []) {
            throw new DomainException('Unsupported catalog ordering.');
        }

        if ($pagination->page() < 1 || $pagination->limit() < 1 || $pagination->limit() > 100) {
            throw new DomainException('Catalog page bounds are invalid.');
        }

        $mapped = [];
        foreach ($order + ['id' => Pagination::ASC] as $field => $direction) {
            $mapped[$fields[$field]] = $direction;
        }

        return $this->page($this->createQueryBuilder(), $pagination, $mapped, $type, $hydrate);
    }
}
