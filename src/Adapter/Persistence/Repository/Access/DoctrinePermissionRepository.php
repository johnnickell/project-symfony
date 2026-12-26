<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Repository\Access;

use App\Adapter\Persistence\Access\AccountCatalogWriteLock;
use App\Adapter\Persistence\Access\PermissionRecord;
use App\Adapter\Persistence\Access\StoredPermission;
use App\Adapter\Persistence\Repository\BaseRepository;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Fight\AccessControl\Domain\AccessControl\Permission\Permission;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionId;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionName;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionRepository;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionTier;
use Fight\AccessControl\Domain\AccessControl\Role\Role;
use Fight\Common\Domain\Repository\Pagination;
use Fight\Common\Domain\Repository\ResultSet;
use UnexpectedValueException;

/**
 * Class DoctrinePermissionRepository
 *
 * Stores authoritative Permissions; this account slice has no Agent or Feature reference writers.
 */
final readonly class DoctrinePermissionRepository extends BaseRepository implements PermissionRepository
{
    /**
     * Constructs DoctrinePermissionRepository
     */
    public function __construct(private Connection $connection, EntityManagerInterface $entityManager)
    {
        parent::__construct($entityManager, PermissionRecord::class);
    }

    /**
     * Serializes complete Permission state for persistence and snapshot comparison
     *
     * @return array{id: string, name: string, managed: int, tier: string, created_at: string, updated_at: string}
     */
    public static function state(Permission $permission): array
    {
        return [
            'id'         => $permission->getId()->toString(),
            'name'       => $permission->getName()->toString(),
            'managed'    => (int) $permission->isManaged(),
            'tier'       => $permission->getTier()->value,
            'created_at' => $permission->getCreatedAt()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u'),
            'updated_at' => $permission->getUpdatedAt()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u')
        ];
    }

    /**
     * @inheritDoc
     */
    public function add(Permission $permission): void
    {
        AccountCatalogWriteLock::lock($this->connection);
        $this->connection->insert('permissions', self::state($permission));
    }

    /**
     * @inheritDoc
     */
    public function getById(PermissionId $id): ?Permission
    {
        return $this->find('r.id = :value', $id->toString());
    }

    /**
     * @inheritDoc
     */
    public function getByName(PermissionName $name): ?Permission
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
            array_map(static fn(PermissionId $id): string => $id->toString(), $ids)
        ));
    }

    /**
     * @inheritDoc
     */
    public function getAll(Pagination $pagination): ResultSet
    {
        return $this->catalogPage(
            $pagination,
            Permission::class,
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
    public function hasFeatureReference(PermissionId $id): bool
    {
        return false;
    }

    /**
     * @inheritDoc
     */
    public function replace(Permission $expected, Permission $replacement): bool
    {
        if (!$this->validateCurrent($expected)) {
            return false;
        }

        $before = self::state($expected);
        $after = self::state($replacement);
        if ($before === $after) {
            return true;
        }

        $mutable = array_flip(['name', 'tier', 'updated_at']);
        if (
            !$expected->isManaged() || array_diff_key($before, $mutable) !== array_diff_key($after, $mutable)
            || ($before['name'] === $after['name'] && $before['tier'] === $after['tier'])
            || ($expected->getTier() !== PermissionTier::SUPER_ADMIN_ONLY
                && $replacement->getTier() === PermissionTier::SUPER_ADMIN_ONLY
                && $this->hasRoleReference($expected->getId(), ordinaryOnly: true))
        ) {
            return false;
        }

        $record = PermissionRecord::class;
        $dql = <<<DQL
            UPDATE $record p SET p.name = :name, p.tier = :tier, p.updatedAt = :updated_at WHERE p.id = :id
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
    public function remove(Permission $permission): bool
    {
        if (!$this->validateCurrent($permission) || $this->hasRoleReference($permission->getId())) {
            return false;
        }

        $this->manager->createQuery('DELETE FROM '.PermissionRecord::class.' p WHERE p.id = :id')->setParameters([
            'id' => $permission->getId()->toString()
        ])->execute();

        return true;
    }

    /**
     * Restores the exact persisted Permission state and rejects unsupported custom state
     *
     * @param array<string, mixed> $row
     */
    private static function hydrate(array $row): Permission
    {
        /** @var array{id: string, name: string, managed: int|numeric-string, tier: string, created_at: string,
         *     updated_at: string} $row
         */
        $id = PermissionId::fromString($row['id']);
        $name = PermissionName::fromString($row['name']);
        $tier = PermissionTier::from($row['tier']);
        $utc = new DateTimeZone('UTC');
        $created = new DateTimeImmutable($row['created_at'], $utc);
        $updated = new DateTimeImmutable($row['updated_at'], $utc);
        if ((bool) $row['managed']) {
            return StoredPermission::restoreManaged($id, $name, $tier, $created, $updated);
        }

        if ($tier !== PermissionTier::ADMIN_SAFE || $created != $updated) {
            throw new UnexpectedValueException('Stored custom Permission state is invalid.');
        }

        return Permission::define($id, $name, $created);
    }

    /**
     * Validates the complete definition under the catalog fence
     */
    private function validateCurrent(Permission $expected): bool
    {
        AccountCatalogWriteLock::lock($this->connection);
        $current = $this->getById($expected->getId());

        return $current !== null && self::state($current) === self::state($expected);
    }

    /**
     * Checks for a Role reference under the catalog fence, excluding Super Admin only for promotion
     */
    private function hasRoleReference(PermissionId $id, bool $ordinaryOnly = false): bool
    {
        $sql = 'SELECT 1 FROM roles WHERE jsonb_exists(permission_ids, ?)';
        $params = [$id->toString()];
        if ($ordinaryOnly) {
            $sql .= ' AND NOT (managed = 1 AND name = ?)';
            $params[] = Role::SUPER_ADMIN_NAME;
        }

        return $this->connection->fetchOne($sql.' LIMIT 1', $params) !== false;
    }

    /**
     * Reads an optional Permission by a unique key
     */
    private function find(string $condition, string $key): ?Permission
    {
        $row = $this->fetch($condition, $key)[0] ?? null;

        return $row === null ? null : self::hydrate($row);
    }
}
