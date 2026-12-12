<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Persistence\Account;

use App\Adapter\Persistence\Account\AccountRows;
use App\Adapter\Persistence\Account\CanonicalEmail;
use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Result;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Mapping\Driver\SimplifiedXmlDriver;
use Doctrine\ORM\ORMSetup;
use PHPUnit\Framework\MockObject\Stub;

/**
 * Trait MappedAccountRows
 *
 * Stubs database results beneath the real XML projection and DQL compiler.
 */
trait MappedAccountRows
{
    /**
     * Maps converted SQL update parameters back to their column names
     *
     * @phpstan-param list<mixed> $parameters
     *
     * @return array<string, mixed>
     */
    private static function writtenColumns(string $sql, array $parameters): array
    {
        preg_match_all('/(\w+) = \?/', $sql, $matches);

        return array_combine($matches[1], $parameters);
    }

    /**
     * Uses the real Doctrine mappings without a live database
     */
    private function mappedRows(Connection&Stub $connection): AccountRows
    {
        $connection->method('getDatabasePlatform')->willReturn(new MySQLPlatform());
        $config = ORMSetup::createConfiguration(true);
        $config->setMetadataDriverImpl(new SimplifiedXmlDriver([
            __DIR__.'/../../../../../database/schema' => 'App\\Adapter\\Persistence\\Account'
        ]));
        $config->enableNativeLazyObjects(true);
        $config->addCustomStringFunction('CANONICAL_EMAIL', CanonicalEmail::class);

        return new AccountRows(new EntityManager($connection, $config));
    }

    /**
     * Builds mapped rows with synthetic identities for ID-only locks
     */
    private function mappedIdLocks(Connection&Stub $connection, ?string $missingId = null): AccountRows
    {
        $connection->method('executeQuery')->willReturnCallback(
            function (string $sql, array $params) use ($missingId): Result {
                $id = $params[0];

                return $id === $missingId ? $this->scalarResult() : $this->projectedResult($sql, ['id' => $id]);
            }
        );

        return $this->mappedRows($connection);
    }

    /**
     * Builds one ORM result, followed by the end-of-results marker
     *
     * @param array<string, mixed> ...$rows
     */
    private function databaseResult(array ...$rows): Result
    {
        $driverRows = array_map(static function (array $row): array {
            $columns = match (true) {
                array_key_exists('email', $row) => [
                    'email', 'pending_email', 'state', 'password_hash', 'authentication_version', 'auth_revision',
                    'canonical_revision', 'reservation_revision', 'assignment_revision', 'role_ids', 'created_at',
                    'updated_at', 'id'
                ],
                array_key_exists('revision', $row) => ['name', 'managed', 'created_at', 'updated_at', 'revision',
                    'permission_ids', 'id'],
                default => ['name', 'managed', 'tier', 'created_at', 'updated_at', 'id']
            };
            $driver = [];
            foreach ($columns as $index => $column) {
                $driver[$column.'_'.$index] = $row[$column];
            }

            return $driver;
        }, $rows);

        return $this->scalarResult(...$driverRows);
    }

    /**
     * Builds successive results for unlocked or locked reads
     *
     * @phpstan-param (array<string, mixed>|false) ...$rows
     *
     * @return Closure(string): Result
     */
    private function projectionSequence(array|false ...$rows): Closure
    {
        return function (string $sql) use (&$rows): Result {
            $row = array_shift($rows);

            return is_array($row) ? $this->projectedResult($sql, $row + ['generation' => 1]) : $this->scalarResult();
        };
    }

    /**
     * Builds fixture rows under the SQL aliases emitted by Doctrine
     *
     * @phpstan-param array<string, mixed> ...$rows
     */
    private function projectedResult(string $sql, array ...$rows): Result
    {
        preg_match_all('/\w+\.(\w+) AS (\w+)/', strstr($sql, ' FROM ', true) ?: '', $matches, PREG_SET_ORDER);
        $driverRows = array_map(static function (array $row) use ($matches): array {
            $driver = [];
            foreach ($matches as [, $column, $alias]) {
                $driver[$alias] = $row[$column];
            }

            return $driver;
        }, $rows);

        return $this->scalarResult(...$driverRows);
    }

    /**
     * Maps the common work identity projection back to its synthetic driver row
     */
    private function discoveryResult(string $owner, string $delivery, bool $expiry): Result
    {
        return $this->scalarResult([
            'user_id_0'                           => $owner,
            'delivery_id_1'                       => $delivery,
            ($expiry ? 'expires_at_2' : 'sclr_2') => '2026-12-02 12:00:00.234567',
            'revision_3'                          => '3',
            'status_4'                            => 'claimed'
        ]);
    }

    /**
     * Builds raw rows for a scalar query
     *
     * @param array<string, mixed> ...$rows
     */
    private function scalarResult(array ...$rows): Result
    {
        $result = $this->createStub(Result::class);
        $result->method('fetchAssociative')->willReturn(...[...array_values($rows), false]);
        $result->method('fetchAllAssociative')->willReturn(array_values($rows));

        return $result;
    }
}
