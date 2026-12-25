<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Account;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use LogicException;

/**
 * Class DbalCatalog
 *
 * Shares the catalog write fence between Role and Permission persistence and bootstrap.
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
            WHERE id = 1 AND current_setting('transaction_isolation') = 'read committed' FOR UPDATE
            SQL;
        if ($connection->fetchOne($sql) === false) {
            throw new LogicException('The account catalog requires its fence row and READ COMMITTED isolation.');
        }
    }

    /**
     * Serializes a catalog timestamp in UTC without truncating microseconds
     */
    public static function timestamp(DateTimeImmutable $at): string
    {
        return $at->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }
}
