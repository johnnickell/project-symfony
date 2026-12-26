<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Access;

use Doctrine\DBAL\Connection;
use LogicException;

/**
 * Class AccountCatalogWriteLock
 *
 * Shares the catalog write fence between Role and Permission persistence and bootstrap.
 */
final class AccountCatalogWriteLock
{
    /**
     * Acquires the catalog fence before any authoritative reference or definition comparison
     */
    public static function lock(Connection $connection): void
    {
        if (!self::tryLock($connection)) {
            throw new LogicException('The account catalog requires its fence row and READ COMMITTED isolation.');
        }
    }

    /**
     * Acquires the same fence, allowing bootstrap to report an unverified installation
     */
    public static function tryLock(Connection $connection): bool
    {
        if (!$connection->isTransactionActive()) {
            return false;
        }

        // The reference reads use the latest committed rows without locking Users or taking a stale snapshot.
        $sql = <<<'SQL'
            SELECT id FROM catalog_fences
            WHERE id = 1 AND current_setting('transaction_isolation') = 'read committed' FOR UPDATE
            SQL;

        return $connection->fetchOne($sql) !== false;
    }
}
