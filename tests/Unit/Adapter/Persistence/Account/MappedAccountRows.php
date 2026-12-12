<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Persistence\Account;

use App\Adapter\Persistence\Account\AccountRows;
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

        return new AccountRows(new EntityManager($connection, $config));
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
        $result = $this->createStub(Result::class);
        $result->method('fetchAssociative')->willReturn(...[...array_values($driverRows), false]);

        return $result;
    }
}
