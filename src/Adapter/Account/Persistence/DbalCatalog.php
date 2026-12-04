<?php

declare(strict_types=1);

namespace App\Adapter\Account\Persistence;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Fight\Common\Domain\Collection\ArrayList;
use Fight\Common\Domain\Exception\DomainException;
use Fight\Common\Domain\Repository\Pagination;
use Fight\Common\Domain\Repository\ResultSet;
use LogicException;

/**
 * Class DbalCatalog
 *
 * Shares the narrow catalog write fence and paging contract between Role and Permission persistence.
 */
final class DbalCatalog
{
    /**
     * Acquires the catalog fence before any authoritative reference or definition comparison
     */
    public static function lock(Connection $connection): void
    {
        if (!$connection->isTransactionActive()) {
            throw new LogicException('Catalog writes require the owning account transaction.');
        }

        // The reference reads use the latest committed rows without locking Users or taking a stale snapshot.
        $sql = <<<'SQL'
            SELECT id FROM account_catalog_fence
            WHERE id = 1 AND @@transaction_isolation = 'READ-COMMITTED' FOR UPDATE
            SQL;
        if ($connection->fetchOne($sql) === false) {
            throw new LogicException('The account catalog requires its fence row and READ COMMITTED isolation.');
        }
    }

    /**
     * Reads one bounded page and its total from the same statement snapshot
     *
     * @template T of object
     * @phpstan-param 'account_role'|'account_permission' $table
     * @phpstan-param class-string<T> $type
     * @phpstan-param callable(array<string, mixed>): T $hydrate
     * @return ResultSet<T>
     */
    public static function page(
        Connection $connection,
        string $table,
        Pagination $pagination,
        string $type,
        callable $hydrate
    ): ResultSet {
        $order = $pagination->orderings();
        if (count($order) > 1 || array_diff(array_keys($order), ['id', 'created_at', 'name']) !== []) {
            throw new DomainException('Unsupported catalog ordering.');
        }

        if ($pagination->page() < 1 || $pagination->limit() < 1 || $pagination->limit() > 100) {
            throw new DomainException('Catalog page bounds are invalid.');
        }

        $order += ['id' => Pagination::ASC];
        $sort = implode(', ', array_map(
            static fn(string $field, string $dir): string => "$field $dir",
            array_keys($order),
            $order
        ));
        $sql = <<<SQL
            WITH catalog_page AS (SELECT * FROM $table ORDER BY $sort LIMIT ? OFFSET ?)
            SELECT catalog_page.*, totals.total FROM (SELECT COUNT(*) AS total FROM $table) AS totals
            LEFT JOIN catalog_page ON TRUE ORDER BY $sort
            SQL;
        $rows = $connection->fetchAllAssociative(
            $sql,
            [$pagination->limit(), $pagination->offset()],
            [ParameterType::INTEGER, ParameterType::INTEGER]
        );
        $items = ArrayList::of($type);
        foreach ($rows as $row) {
            if ($row['id'] !== null) {
                $items->add($hydrate($row));
            }
        }

        /** @var int|numeric-string $total */
        $total = $rows[0]['total'] ?? 0;

        return ResultSet::strict($pagination->page(), $pagination->perPage(), (int) $total, $items);
    }

    /**
     * Serializes a catalog timestamp in UTC without truncating microseconds
     */
    public static function timestamp(DateTimeImmutable $at): string
    {
        return $at->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }
}
