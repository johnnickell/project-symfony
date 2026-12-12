<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Persistence\Account;

use App\Adapter\Persistence\Account\AccountRows;
use App\Adapter\Persistence\Account\DbalCatalog;
use App\Adapter\Persistence\Repository\Account\DoctrinePermissionRepository;
use App\Adapter\Persistence\Repository\Account\DoctrineRoleRepository;
use App\Adapter\Persistence\Repository\Account\DoctrineUserRepository;
use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Result;
use Fight\AccessControl\Domain\AccessControl\Permission\Permission;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionId;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionName;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionTier;
use Fight\AccessControl\Domain\AccessControl\Role\Exception\RoleConflictException;
use Fight\AccessControl\Domain\AccessControl\Role\Role;
use Fight\AccessControl\Domain\AccessControl\Role\RoleId;
use Fight\AccessControl\Domain\AccessControl\Role\RoleName;
use Fight\Common\Domain\Exception\DomainException;
use Fight\Common\Domain\Repository\Pagination;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

/**
 * Class DbalCatalogTest
 */
#[CoversClass(AccountRows::class)]
#[CoversClass(DbalCatalog::class)]
#[CoversClass(DoctrinePermissionRepository::class)]
#[CoversClass(DoctrineRoleRepository::class)]
#[UsesClass(DoctrineUserRepository::class)]
final class DbalCatalogTest extends TestCase
{
    use MappedAccountRows;

    private const string ROLE = '018bcfe5-6800-7000-8000-000000000021';

    private const string PERMISSION = '018bcfe5-6800-7000-8000-000000000022';

    /**
     * Hydrates complete catalog state and uses the admitted sort for page and total
     */
    public function testCatalogReadsPreserveRevisionTierAndTotal(): void
    {
        $permission = self::permission()->reconcileManaged(
            PermissionName::fromString('MANAGE_USERS'),
            PermissionTier::SUPER_ADMIN_ONLY,
            new DateTimeImmutable('2026-12-02 12:03:00.987654Z')
        );
        $role = self::role(Role::SUPER_ADMIN_NAME, [$permission->getId()]);
        $roleRow = self::roleRow($role);
        $permissionRow = self::permissionRow($permission);
        $connection = $this->createStub(Connection::class);
        $connection->method('executeQuery')->willReturn(
            $this->databaseResult($roleRow),
            $this->databaseResult($permissionRow),
            $this->databaseResult(),
            $this->databaseResult($roleRow),
            $this->databaseResult($roleRow),
            $this->databaseResult($permissionRow),
            $this->databaseResult($permissionRow)
        );
        $connection->method('fetchAllAssociative')->willReturnCallback(
            static function (string $sql, array $params = []) use ($roleRow, $permissionRow): array {
                if (str_contains($sql, 'ORDER BY name DESC, id ASC LIMIT ? OFFSET ?')) {
                    self::assertSame([1, 0], $params);

                    return [$roleRow + ['total' => 3]];
                }

                if (str_contains($sql, 'ORDER BY created_at DESC, id ASC LIMIT ? OFFSET ?')) {
                    self::assertSame([1, 4], $params);

                    return [['id' => null, 'total' => 3]];
                }

                return str_contains($sql, 'account_role') ? [$roleRow] : [$permissionRow];
            }
        );
        [$roles, $permissions] = $this->repositories($connection);

        self::assertSame(true, $roles->getByName($role->getName())?->hasSameState($role));
        $current = $permissions->getByName($permission->getName());
        self::assertSame(PermissionTier::SUPER_ADMIN_ONLY, $current?->getTier());
        self::assertSame('987654', $current->getUpdatedAt()->format('u'));
        self::assertNull($roles->getById($role->getId()));
        self::assertCount(1, $roles->getByIds([$role->getId()]));
        self::assertCount(1, $roles->getManaged());
        self::assertCount(1, $roles->getContainingPermission($permission->getId()));
        self::assertCount(1, $permissions->getManaged());
        self::assertCount(1, $permissions->getByIds([$permission->getId()]));
        self::assertFalse($permissions->hasFeatureReference($permission->getId()));
        $first = $roles->getAll(Pagination::strict(1, 1, ['name' => 'DESC']));
        self::assertCount(1, $first);
        self::assertSame(3, $first->totalRecords());
        $pastEnd = $permissions->getAll(Pagination::strict(5, 1, ['created_at' => 'DESC']));
        self::assertCount(0, $pastEnd);
        self::assertSame(3, $pastEnd->totalRecords());
    }

    /**
     * Rejects any table sort outside the allowed fields
     */
    public function testSearchIsNotASortField(): void
    {
        $this->expectException(DomainException::class);
        [, $permissions] = $this->repositories($this->createStub(Connection::class));
        $permissions->getAll(Pagination::strict(1, 1, ['search' => 'ASC']));
    }

    /**
     * Rejects oversized catalog requests before querying
     */
    public function testPageSizeIsBounded(): void
    {
        $this->expectException(DomainException::class);
        [$roles] = $this->repositories($this->createStub(Connection::class));
        $roles->getAll(Pagination::strict(1, 101));
    }

    /**
     * Fails closed for a corrupted Role membership list
     */
    public function testMalformedRoleCannotBecomeAuthoritative(): void
    {
        $role = self::role();
        $connection = $this->createStub(Connection::class);
        $connection->method('executeQuery')->willReturn($this->databaseResult(
            ['permission_ids' => '[15]'] + self::roleRow($role)
        ));
        [$roles] = $this->repositories($connection);
        $this->expectException(UnexpectedValueException::class);
        $roles->getById($role->getId());
    }

    /**
     * Fails closed for a protected custom Permission
     */
    public function testMalformedPermissionCannotBecomeAuthoritative(): void
    {
        $permission = self::permission(false);
        $connection = $this->createStub(Connection::class);
        $connection->method('executeQuery')->willReturn($this->databaseResult(
            ['tier' => PermissionTier::SUPER_ADMIN_ONLY->value] + self::permissionRow($permission)
        ));
        [, $permissions] = $this->repositories($connection);
        $this->expectException(UnexpectedValueException::class);
        $permissions->getById($permission->getId());
    }

    /**
     * Requires an enclosing transaction even for validation without a write
     */
    public function testValidationRequiresTheAccountTransaction(): void
    {
        [$roles] = $this->repositories($this->createStub(Connection::class));
        $this->expectException(LogicException::class);
        $roles->validateCurrent(self::role());
    }

    /**
     * Refuses to compare references when the common fence cannot be acquired
     */
    public function testMissingFenceCannotAdmitAReference(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('isTransactionActive')->willReturn(true);
        $connection->method('fetchOne')->willReturn(false);
        [$roles] = $this->repositories($connection);
        $this->expectException(LogicException::class);
        $roles->validatePermissionReference(self::permission()->getId());
    }

    /**
     * Records initial Role incarnations in the same savepoint as the Role and stores Permission definitions
     */
    public function testAddsCompleteAuthoritativeDefinitions(): void
    {
        $permission = self::permission(false);
        $role = self::role('ROLE_EDITOR', [$permission->getId()]);
        $connection = $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturn(true);
        $connection->expects($this->exactly(2))->method('fetchOne')->with(
            $this->stringContains('FOR UPDATE')
        )->willReturn(1);
        $connection->method('executeQuery')->willReturn($this->databaseResult(self::permissionRow($permission)));
        $connection->method('transactional')->willReturnCallback(static fn(Closure $write) => $write());
        $connection->expects($this->exactly(3))->method('insert')->willReturnCallback(
            static function (string $table, array $data) use ($role): int {
                match ($table) {
                    'account_role_incarnation' => self::assertSame(
                        substr($role->getRevision()->toString(), 0, 36),
                        $data['id']
                    ),
                    'account_permission' => self::assertSame('ADMIN_SAFE', $data['tier']),
                    'account_role' => self::assertSame($role->getRevision()->toString(), $data['revision']),
                    default => self::fail('Unexpected catalog store')
                };

                return 1;
            }
        );
        [$roles, $permissions] = $this->repositories($connection);
        $permissions->add($permission);
        $roles->add($role);
    }

    /**
     * Rejects duplicate canonical identity or reused incarnation as a conflict
     */
    public function testDuplicateRoleDoesNotEscapeAsAnUnsafeStorageError(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('isTransactionActive')->willReturn(true);
        $connection->method('fetchOne')->willReturn(1);
        $connection->method('transactional')->willThrowException(
            $this->createStub(UniqueConstraintViolationException::class)
        );
        $connection->method('executeQuery')->willReturn($this->databaseResult());
        [$roles] = $this->repositories($connection);
        $this->expectException(RoleConflictException::class);
        $roles->add(self::role());
    }

    /**
     * Rejects membership of an ordinary managed Role in a protected Permission
     */
    public function testOrdinaryManagedRoleCannotCarryProtectedMembership(): void
    {
        $permission = self::permission()->reconcileManaged(
            PermissionName::fromString('READ_USERS'),
            PermissionTier::SUPER_ADMIN_ONLY,
            self::time()
        );
        $role = Role::defineManaged(
            RoleId::fromString(self::ROLE),
            RoleName::fromString('ROLE_MANAGER'),
            [$permission->getId()],
            self::time()
        );
        $connection = $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturn(true);
        $connection->method('fetchOne')->willReturn(1);
        $connection->method('executeQuery')->willReturn($this->databaseResult(self::permissionRow($permission)));
        $connection->expects($this->never())->method('insert');
        [$roles] = $this->repositories($connection);
        $this->expectException(RoleConflictException::class);
        $roles->add($role);
    }

    /**
     * Compares complete Permission definitions even for no-op authorization
     */
    public function testCustomGrantUsesTheCurrentFencedPermission(): void
    {
        $permission = self::permission();
        $connection = $this->createStub(Connection::class);
        $connection->method('isTransactionActive')->willReturn(true);
        $connection->method('fetchOne')->willReturn(1);
        $connection->method('executeQuery')->willReturn(
            $this->databaseResult(self::permissionRow($permission)),
            $this->databaseResult(self::permissionRow($permission)),
            $this->databaseResult(['updated_at' => '2026-12-02 12:00:01.000000'] + self::permissionRow($permission)),
            $this->databaseResult()
        );
        [$roles] = $this->repositories($connection);
        self::assertTrue($roles->validatePermissionReference($permission->getId()));
        self::assertTrue($roles->validateCustomPermissionGrant($permission));
        self::assertFalse($roles->validateCustomPermissionGrant($permission));
        self::assertFalse($roles->validatePermissionReference($permission->getId()));
    }

    /**
     * Supports one actual Role succession but not stale, revision-only or redundant changes
     */
    public function testRoleReplacementAdvancesExactlyOneState(): void
    {
        $role = self::role();
        $renamed = $role->renameCustom(RoleName::fromString('ROLE_RENAMED'), self::time());
        $row = self::roleRow($role);
        $connection = $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturn(true);
        $connection->method('fetchOne')->willReturn(1);
        $connection->method('executeQuery')->willReturnCallback(
            function (string $sql) use ($row): Result {
                static $reads = 0;
                if (str_contains($sql, 'account_permission')) {
                    return $this->databaseResult();
                }

                return $this->databaseResult(++$reads === 1 ? self::roleRow(self::role()) : $row);
            }
        );
        $attempt = 0;
        $duplicate = $this->createStub(UniqueConstraintViolationException::class);
        $connection->expects($this->exactly(2))->method('executeStatement')->with(
            $this->stringContains('UPDATE account_role'),
            ['ROLE_RENAMED', '2026-12-02 12:00:00.123456', $renamed->getRevision()->toString(), '[]', self::ROLE]
        )->willReturnCallback(static function () use (&$attempt, $duplicate): int {
            return ++$attempt === 1 ? 1 : throw $duplicate;
        });
        [$roles] = $this->repositories($connection);

        self::assertFalse($roles->replace($role, $renamed));
        self::assertTrue($roles->replace($role, $role));
        self::assertFalse($roles->replace($role, self::role()));
        self::assertTrue($roles->replace($role, $renamed));
        self::assertFalse($roles->replace($role, $renamed));
    }

    /**
     * Checks all User assignments while holding the same Role fence before removing it
     */
    public function testAssignedOrStaleRoleCannotBeRemoved(): void
    {
        $role = self::role();
        $connection = $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturn(true);
        $connection->method('fetchOne')->willReturn(1, 1, 1, false, 1);
        $connection->method('executeQuery')->willReturn(
            $this->databaseResult(self::roleRow($role)),
            $this->databaseResult(self::roleRow($role)),
            $this->databaseResult()
        );
        $connection->expects($this->once())->method('executeStatement')->with(
            'DELETE FROM account_role WHERE id = ?',
            [self::ROLE]
        );
        [$roles] = $this->repositories($connection);
        self::assertFalse($roles->remove($role));
        self::assertTrue($roles->remove($role));
        self::assertFalse($roles->remove($role));
    }

    /**
     * Blocks Permission tier promotion and removal when stored membership requires the definition
     */
    public function testPermissionMutationChecksMembershipAndFreshness(): void
    {
        $permission = self::permission();
        $promoted = $permission->reconcileManaged(
            PermissionName::fromString('READ_USERS'),
            PermissionTier::SUPER_ADMIN_ONLY,
            self::time()
        );
        $unrelated = self::permission(false);
        $row = self::permissionRow($permission);
        $connection = $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturn(true);
        $connection->method('fetchOne')->willReturn(1);
        $connection->method('executeQuery')->willReturn(
            $this->databaseResult(),
            $this->databaseResult($row),
            $this->databaseResult($row),
            $this->databaseResult($row),
            $this->databaseResult($row)
        );
        $connection->expects($this->never())->method('executeStatement');
        [, $permissions] = $this->repositories($connection);

        self::assertFalse($permissions->replace($permission, $permission));
        self::assertTrue($permissions->replace($permission, $permission));
        self::assertFalse($permissions->replace($permission, $unrelated));
        self::assertFalse($permissions->replace($permission, $promoted));
        self::assertFalse($permissions->remove($permission));
    }

    /**
     * Writes a qualified Permission successor and removes only an unreferenced current definition
     */
    public function testUnreferencedPermissionCanBeUpdatedOrRemoved(): void
    {
        $permission = self::permission();
        $replacement = $permission->reconcileManaged(
            PermissionName::fromString('MANAGE_USERS'),
            PermissionTier::ADMIN_SAFE,
            self::time()
        );
        $connection = $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturn(true);
        $connection->method('fetchOne')->willReturnCallback(
            static fn(string $sql): int|false => str_contains($sql, 'JSON_CONTAINS') ? false : 1
        );
        $connection->method('executeQuery')->willReturnCallback(
            fn(): Result => $this->databaseResult(self::permissionRow($permission))
        );
        $attempt = 0;
        $duplicate = $this->createStub(UniqueConstraintViolationException::class);
        $connection->expects($this->exactly(3))->method('executeStatement')->willReturnCallback(
            static function (string $sql, array $parameters) use (&$attempt, $duplicate): int {
                if (++$attempt === 3) {
                    self::assertSame('DELETE FROM account_permission WHERE id = ?', $sql);
                    self::assertSame([self::PERMISSION], $parameters);

                    return 1;
                }

                self::assertStringContainsString('UPDATE account_permission', $sql);
                self::assertSame(
                    ['MANAGE_USERS', 'ADMIN_SAFE', '2026-12-02 12:00:00.123456', self::PERMISSION],
                    $parameters
                );

                return $attempt === 1 ? throw $duplicate : 1;
            }
        );
        [, $permissions] = $this->repositories($connection);
        self::assertFalse($permissions->replace($permission, $replacement));
        self::assertTrue($permissions->replace($permission, $replacement));
        self::assertTrue($permissions->remove($permission));
    }

    /**
     * Uses both repositories on one connection
     *
     * @return array{DoctrineRoleRepository, DoctrinePermissionRepository}
     */
    private function repositories(Connection&Stub $connection): array
    {
        $rows = $this->mappedRows($connection);
        $permissions = new DoctrinePermissionRepository($connection, $rows);

        return [new DoctrineRoleRepository($connection, $permissions, $rows), $permissions];
    }

    /**
     * Creates a synthetic catalog Role
     *
     * @phpstan-param list<PermissionId> $ids
     */
    private static function role(string $name = 'ROLE_EDITOR', array $ids = []): Role
    {
        $id = RoleId::fromString(self::ROLE);
        $role = RoleName::fromString($name);

        if ($name === Role::SUPER_ADMIN_NAME) {
            return Role::defineManaged($id, $role, $ids, self::time());
        }

        return Role::define($id, $role, $ids, self::time());
    }

    /**
     * Creates a synthetic Permission definition
     */
    private static function permission(bool $managed = true): Permission
    {
        $id = PermissionId::fromString(self::PERMISSION);
        $name = PermissionName::fromString('READ_USERS');

        if ($managed) {
            return Permission::defineManaged($id, $name, PermissionTier::ADMIN_SAFE, self::time());
        }

        return Permission::define($id, $name, self::time());
    }

    /**
     * Supplies a driver row independently of the adapter serializer
     *
     * @return array<string, int|string>
     */
    private static function roleRow(Role $role): array
    {
        return [
            'id'             => self::ROLE,
            'name'           => $role->getName()->toString(),
            'permission_ids' => $role->getPermissionIds() === [] ? '[]' : '["'.self::PERMISSION.'"]',
            'managed'        => $role->isManaged() ? 1 : 0,
            'created_at'     => '2026-12-02 12:00:00.123456',
            'updated_at'     => '2026-12-02 12:00:00.123456',
            'revision'       => $role->getRevision()->toString()
        ];
    }

    /**
     * Supplies the driver representation of a synthetic Permission
     *
     * @return array<string, int|string>
     */
    private static function permissionRow(Permission $permission): array
    {
        return [
            'id'         => self::PERMISSION,
            'name'       => $permission->getName()->toString(),
            'tier'       => $permission->getTier()->value,
            'managed'    => $permission->isManaged() ? 1 : 0,
            'created_at' => '2026-12-02 12:00:00.123456',
            'updated_at' => $permission->getUpdatedAt()->format('Y-m-d H:i:s.u')
        ];
    }

    /**
     * Returns a fixed timestamp with microsecond precision
     */
    private static function time(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-02T12:00:00.123456Z');
    }
}
