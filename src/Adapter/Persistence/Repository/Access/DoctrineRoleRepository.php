<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Repository\Access;

use App\Adapter\Persistence\Access\AccountCatalogWriteLock;
use App\Adapter\Persistence\Access\RoleRecord;
use App\Adapter\Persistence\Repository\BaseRepository;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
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
 * Class DoctrineRoleRepository
 *
 * Persists Role state and fences references for account assignments and Permission eligibility.
 */
final readonly class DoctrineRoleRepository extends BaseRepository implements RoleRepository
{
    /**
     * Constructs DoctrineRoleRepository
     */
    public function __construct(
        private Connection $connection,
        private DoctrinePermissionRepository $permissions,
        EntityManagerInterface $entityManager
    ) {
        parent::__construct($entityManager, RoleRecord::class);
    }

    /**
     * @inheritDoc
     */
    public function add(Role $role): void
    {
        AccountCatalogWriteLock::lock($this->connection);
        if (!$role->getRevision()->isInitial() || !$this->hasEligibleMembership($role)) {
            throw new RoleConflictException();
        }

        try {
            $this->connection->transactional(function () use ($role): void {
                $this->connection->insert('role_incarnations', [
                    'id' => substr($role->getRevision()->toString(), 0, 36)
                ]);
                $this->connection->insert('roles', self::state($role));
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
        return $this->find('r.id = :value', $id->toString());
    }

    /**
     * @inheritDoc
     */
    public function getByName(RoleName $name): ?Role
    {
        return $this->find('r.name = :value', $name->toString());
    }

    /**
     * @inheritDoc
     */
    public function getByIds(array $ids): array
    {
        return array_map(self::hydrate(...), $this->fetch(
            'r.id IN (:value)',
            array_map(static fn(RoleId $id): string => $id->toString(), $ids)
        ));
    }

    /**
     * @inheritDoc
     */
    public function getAll(Pagination $pagination): ResultSet
    {
        return $this->catalogPage(
            $pagination,
            Role::class,
            self::hydrate(...),
            sortByName: true
        );
    }

    /**
     * @inheritDoc
     */
    public function getManaged(): array
    {
        return array_map(self::hydrate(...), $this->fetch('r.managed = :value', '1'));
    }

    /**
     * @inheritDoc
     */
    public function getContainingPermission(PermissionId $id): array
    {
        return array_map(self::hydrate(...), $this->connection->fetchAllAssociative(
            'SELECT * FROM roles WHERE jsonb_exists(permission_ids, ?) ORDER BY id',
            [$id->toString()]
        ));
    }

    /**
     * @inheritDoc
     */
    public function validatePermissionReference(PermissionId $permissionId): bool
    {
        AccountCatalogWriteLock::lock($this->connection);

        return $this->permissions->getById($permissionId) !== null;
    }

    /**
     * @inheritDoc
     */
    public function validateCustomPermissionGrant(Permission $expected): bool
    {
        AccountCatalogWriteLock::lock($this->connection);
        $current = $this->permissions->getById($expected->getId());

        return $current?->getTier() === PermissionTier::ADMIN_SAFE
            && DoctrinePermissionRepository::state($current) === DoctrinePermissionRepository::state($expected);
    }

    /**
     * @inheritDoc
     */
    public function validateCurrent(Role $expected): bool
    {
        AccountCatalogWriteLock::lock($this->connection);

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

        $record = RoleRecord::class;
        $dql = <<<DQL
            UPDATE $record r SET r.name = :name, r.updatedAt = :updated_at,
                r.revision = :revision, r.permissionIds = :permission_ids WHERE r.id = :id
            DQL;
        try {
            $this->connection->transactional(function () use ($dql, $after, $mutable): void {
                $this->manager->createQuery($dql)
                    ->setParameters(array_intersect_key($after, $mutable + ['id' => true]))->execute();
            });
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
            || DoctrineUserRepository::roleIsAssigned($this->connection, $role->getId())
        ) {
            return false;
        }

        $this->manager->createQuery('DELETE FROM '.RoleRecord::class.' r WHERE r.id = :id')->setParameters([
            'id' => $role->getId()->toString()
        ])->execute();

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
            'created_at'     => $role->getCreatedAt()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u'),
            'updated_at'     => $role->getUpdatedAt()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u'),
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
    private function find(string $condition, string $key): ?Role
    {
        $row = $this->fetch($condition, $key)[0] ?? null;

        return $row === null ? null : self::hydrate($row);
    }
}
