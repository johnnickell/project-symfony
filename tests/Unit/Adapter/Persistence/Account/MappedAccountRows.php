<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Persistence\Account;

use App\Adapter\Persistence\Account\CanonicalEmail;
use App\Adapter\Persistence\Account\GrantGeneration;
use App\Adapter\Persistence\Account\GrantMapping;
use App\Adapter\Persistence\Repository\Account\DoctrineRefreshSessionRepository;
use App\Adapter\Persistence\Repository\Account\DoctrineUserRepository;
use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Result;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Mapping\Driver\SimplifiedXmlDriver;
use Doctrine\ORM\ORMSetup;
use Doctrine\Persistence\Mapping\Driver\MappingDriverChain;
use Fight\AccessControl\Application\AccessControl\PasswordResetGrant\Service\PasswordResetRevocationService;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationGrant;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\PasswordResetGrant;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\PasswordResetGrantRepository;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionId;
use Fight\AccessControl\Domain\AccessControl\Role\RoleRepository;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use PHPUnit\Framework\MockObject\MockObject;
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
     * Returns the EntityManager used by class-bound repository fixtures
     */
    private function mappedManager(Connection&Stub $connection, bool $grants = false): EntityManager
    {
        $connection->method('getDatabasePlatform')->willReturn(new MySQLPlatform());
        $config = ORMSetup::createConfiguration(true);
        $driver = new MappingDriverChain();
        $driver->addDriver(new SimplifiedXmlDriver([
            __DIR__.'/../../../../../database/schema' => 'App\\Adapter\\Persistence\\Account'
        ]), 'App\\Adapter\\Persistence\\Account');
        if ($grants) {
            $driver->addDriver(new GrantMapping(), GrantMapping::PACKAGE_NAMESPACE);
        }

        $config->setMetadataDriverImpl($driver);
        $config->enableNativeLazyObjects(true);
        $config->addCustomStringFunction('CANONICAL_EMAIL', CanonicalEmail::class);
        $config->addCustomNumericFunction('GRANT_GENERATION', GrantGeneration::class);

        return new EntityManager($connection, $config);
    }

    /**
     * Asserts the delivery is erased before the authority is revoked, without rewriting identity
     */
    private function expectTerminalWrites(
        Connection&MockObject $connection,
        string $table,
        ActivationGrant|PasswordResetGrant $grant
    ): void {
        $write = 0;
        $connection->expects($this->exactly(2))->method('executeStatement')->willReturnCallback(
            static function (string $sql, array $parameters) use ($grant, $table, &$write): int {
                self::assertStringStartsWith('UPDATE '.$table.' ', $sql);
                $fields = self::writtenColumns($sql, $parameters);
                if (++$write === 1) {
                    self::assertSame($grant->getDelivery()->getId()->toString(), $fields['delivery_id']);
                    self::assertNull($fields['ciphertext']);
                } else {
                    self::assertSame($grant->getId()->toString(), $fields['id']);
                    self::assertSame('2026-12-02 12:00:00.234567', $fields['revoked_at']);
                    self::assertArrayNotHasKey('origin', $fields);
                }

                return 1;
            }
        );
    }

    /**
     * Builds mapped repositories with synthetic identities for ID-only locks
     *
     * @return array{Closure(UserId): bool, Closure(RefreshSessionId): bool}
     */
    private function mappedIdLocks(Connection&Stub $connection, ?string $missingId = null): array
    {
        $connection->method('executeQuery')->willReturnCallback(
            function (string $sql, array $params) use ($missingId): Result {
                $id = $params[0];

                return $id === $missingId ? $this->scalarResult() : $this->projectedResult($sql, ['id' => $id]);
            }
        );

        return $this->authorityLocks($connection);
    }

    /**
     * Returns owning locks over a connection with already configured test results
     *
     * @return array{Closure(UserId): bool, Closure(RefreshSessionId): bool}
     */
    private function authorityLocks(Connection&Stub $connection): array
    {
        $manager = $this->mappedManager($connection);
        $sessions = new DoctrineRefreshSessionRepository($connection, $manager);
        $users = new DoctrineUserRepository(
            $connection,
            $sessions,
            $this->createStub(RoleRepository::class),
            new PasswordResetRevocationService($this->createStub(PasswordResetGrantRepository::class)),
            $manager
        );

        return [$users->lock(...), $sessions->lock(...)];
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
