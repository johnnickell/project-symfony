<?php

declare(strict_types=1);

namespace App\Adapter\Account\Persistence;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Fight\AccessControl\Domain\AccessControl\Permission\Permission;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionId;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionTier;
use Fight\AccessControl\Domain\AccessControl\Role\Exception\RoleConflictException;
use Fight\AccessControl\Domain\AccessControl\Role\Role;
use Fight\AccessControl\Domain\AccessControl\Role\RoleId;
use Fight\AccessControl\Domain\AccessControl\Role\RoleName;
use Fight\AccessControl\Domain\AccessControl\Role\RoleRepository;
use Fight\AccessControl\Domain\AccessControl\Role\RoleRevision;
use Fight\Common\Domain\Repository\Pagination;
use Fight\Common\Domain\Repository\ResultSet;
use UnexpectedValueException;

/**
 * Class DbalRoleRepository
 *
 * Persists Role state and fences references for account assignments and Permission eligibility.
 */
final readonly class DbalRoleRepository implements RoleRepository
{
    /**
     * Constructs DbalRoleRepository
     */
    public function __construct(private Connection $connection, private DbalPermissionRepository $permissions)
    {
    }

    /**
     * @inheritDoc
     */
    public function add(Role $role): void
    {
        DbalCatalog::lock($this->connection);
        if (!$role->getRevision()->isInitial() || !$this->hasEligibleMembership($role)) {
            throw new RoleConflictException();
        }

        try {
            $this->connection->transactional(function () use ($role): void {
                $this->connection->insert('account_role_incarnation', [
                    'id' => substr($role->getRevision()->toString(), 0, 36)
                ]);
                $this->connection->insert('account_role', self::state($role));
            });
        } catch (UniqueConstraintViolationException) {
            throw new RoleConflictException();
        }
    }

    /**
     * @inheritDoc
     */
    public function getById(RoleId $id): ?Role
    {
        return $this->find('SELECT * FROM account_role WHERE id = ?', $id->toString());
    }

    /**
     * @inheritDoc
     */
    public function getByName(RoleName $name): ?Role
    {
        return $this->find('SELECT * FROM account_role WHERE name = ?', $name->toString());
    }

    /**
     * @inheritDoc
     */
    public function getByIds(array $ids): array
    {
        return array_map(self::hydrate(...), $this->connection->fetchAllAssociative(
            'SELECT * FROM account_role WHERE id IN (?) ORDER BY id',
            [array_map(static fn(RoleId $id): string => $id->toString(), $ids)],
            [ArrayParameterType::STRING]
        ));
    }

    /**
     * @inheritDoc
     */
    public function getAll(Pagination $pagination): ResultSet
    {
        return DbalCatalog::page($this->connection, 'account_role', $pagination, Role::class, self::hydrate(...));
    }

    /**
     * @inheritDoc
     */
    public function getManaged(): array
    {
        return array_map(self::hydrate(...), $this->connection->fetchAllAssociative(
            'SELECT * FROM account_role WHERE managed = 1 ORDER BY id'
        ));
    }

    /**
     * @inheritDoc
     */
    public function getContainingPermission(PermissionId $id): array
    {
        return array_map(self::hydrate(...), $this->connection->fetchAllAssociative(
            'SELECT * FROM account_role WHERE JSON_CONTAINS(permission_ids, JSON_QUOTE(?)) ORDER BY id',
            [$id->toString()]
        ));
    }

    /**
     * @inheritDoc
     */
    public function validatePermissionReference(PermissionId $permissionId): bool
    {
        DbalCatalog::lock($this->connection);

        return $this->permissions->getById($permissionId) !== null;
    }

    /**
     * @inheritDoc
     */
    public function validateCustomPermissionGrant(Permission $expected): bool
    {
        DbalCatalog::lock($this->connection);
        $current = $this->permissions->getById($expected->getId());

        return $current?->getTier() === PermissionTier::ADMIN_SAFE
            && DbalPermissionRepository::state($current) === DbalPermissionRepository::state($expected);
    }

    /**
     * @inheritDoc
     */
    public function validateCurrent(Role $expected): bool
    {
        DbalCatalog::lock($this->connection);

        return $this->getById($expected->getId())?->hasSameState($expected) === true;
    }

    /**
     * @inheritDoc
     */
    public function replace(Role $expected, Role $replacement): bool
    {
        if (!$this->validateCurrent($expected) || !$this->hasEligibleMembership($replacement)) {
            return false;
        }

        if ($expected->hasSameState($replacement)) {
            return true;
        }

        $before = self::state($expected);
        $after = self::state($replacement);
        $mutable = array_flip(['name', 'permission_ids', 'revision', 'updated_at']);
        if (
            array_diff_key($before, $mutable) !== array_diff_key($after, $mutable)
            || self::isSuperAdmin($expected) !== self::isSuperAdmin($replacement)
            || ($before['name'] === $after['name'] && $before['permission_ids'] === $after['permission_ids'])
            || !$expected->getRevision()->next()->equals($replacement->getRevision())
        ) {
            return false;
        }

        try {
            $this->connection->update('account_role', array_intersect_key($after, $mutable), ['id' => $before['id']]);
        } catch (UniqueConstraintViolationException) {
            return false;
        }

        return true;
    }

    /**
     * @inheritDoc
     */
    public function remove(Role $role): bool
    {
        if (
            !$this->validateCurrent($role)
            || DbalUserRepository::roleIsAssigned($this->connection, $role->getId())
        ) {
            return false;
        }

        $this->connection->delete('account_role', ['id' => $role->getId()->toString()]);

        return true;
    }

    /**
     * Identifies the uniquely named managed Role eligible for protected Permissions
     */
    private static function isSuperAdmin(Role $role): bool
    {
        return $role->isManaged() && $role->getName()->toString() === Role::SUPER_ADMIN_NAME;
    }

    /**
     * Restores complete Role state including incarnation and revision
     *
     * @param array<string, mixed> $row
     */
    private static function hydrate(array $row): Role
    {
        /** @var array{id: string, name: string, managed: int|numeric-string, created_at: string, updated_at: string,
         *     revision: string, permission_ids: string} $row
         */
        $ids = json_decode($row['permission_ids'], flags: JSON_THROW_ON_ERROR);
        if (!is_array($ids) || !array_is_list($ids) || !array_all($ids, static fn(mixed $id): bool => is_string($id))) {
            throw new UnexpectedValueException('Stored Role membership must be a list of Permission IDs.');
        }

        $utc = new DateTimeZone('UTC');

        return Role::reconstitute(
            RoleId::fromString($row['id']),
            RoleName::fromString($row['name']),
            array_map(PermissionId::fromString(...), $ids),
            (bool) $row['managed'],
            new DateTimeImmutable($row['created_at'], $utc),
            new DateTimeImmutable($row['updated_at'], $utc),
            RoleRevision::fromString($row['revision'])
        );
    }

    /**
     * Serializes complete Role state, with membership stored as a set
     *
     * @return array{id: string, name: string, managed: int, created_at: string, updated_at: string,
     *     revision: string, permission_ids: string}
     */
    private static function state(Role $role): array
    {
        $ids = array_map(static fn(PermissionId $id): string => $id->toString(), $role->getPermissionIds());
        sort($ids, SORT_STRING);

        return [
            'id'             => $role->getId()->toString(),
            'name'           => $role->getName()->toString(),
            'managed'        => (int) $role->isManaged(),
            'created_at'     => DbalCatalog::timestamp($role->getCreatedAt()),
            'updated_at'     => DbalCatalog::timestamp($role->getUpdatedAt()),
            'revision'       => $role->getRevision()->toString(),
            'permission_ids' => json_encode($ids, JSON_THROW_ON_ERROR)
        ];
    }

    /**
     * Checks every replacement membership under the already-held catalog fence
     */
    private function hasEligibleMembership(Role $role): bool
    {
        $ids = $role->getPermissionIds();
        $authoritative = $this->permissions->getByIds($ids);

        return count($ids) === count($authoritative) && (self::isSuperAdmin($role) || array_all(
            $authoritative,
            static fn(Permission $p): bool => $p->getTier() === PermissionTier::ADMIN_SAFE
        ));
    }

    /**
     * Reads an optional Role by a unique key
     */
    private function find(string $sql, string $key): ?Role
    {
        $row = $this->connection->fetchAssociative($sql, [$key]);

        return $row === false ? null : self::hydrate($row);
    }
}
