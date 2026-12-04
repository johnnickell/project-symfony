<?php

declare(strict_types=1);

namespace App\Application\Account;

use DateTimeImmutable;
use Fight\AccessControl\Domain\AccessControl\Audit\AuditAction;
use Fight\AccessControl\Domain\AccessControl\Audit\AuditEvidence;
use Fight\AccessControl\Domain\AccessControl\Audit\AuditEvidenceRepository;
use Fight\AccessControl\Domain\AccessControl\Audit\AuditManagedRoleOutcome;
use Fight\AccessControl\Domain\AccessControl\Audit\AuditPermissionOutcome;
use Fight\AccessControl\Domain\AccessControl\Audit\AuditPermissionState;
use Fight\AccessControl\Domain\AccessControl\Audit\AuditRoleRevisions;
use Fight\AccessControl\Domain\AccessControl\Audit\AuditSubject;
use Fight\AccessControl\Domain\AccessControl\Audit\SystemId;
use Fight\AccessControl\Domain\AccessControl\Permission\Permission;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionId;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionName;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionRepository;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionTier;
use Fight\AccessControl\Domain\AccessControl\Role\Role;
use Fight\AccessControl\Domain\AccessControl\Role\RoleId;
use Fight\AccessControl\Domain\AccessControl\Role\RoleName;
use Fight\AccessControl\Domain\AccessControl\Role\RoleRepository;
use LogicException;

/**
 * Class HumanAccountPolicy
 *
 * Initializes the managed authority for the local human account slice only
 */
final readonly class HumanAccountPolicy
{
    // Account subset of Agent OS cdee9f7d:database/seeds/{roles,permissions}.json.
    public const array ROLE_IDS = [
        'ROLE_USER'            => '01a132ed-a1d6-4d5a-ba84-55c8cafc8f43',
        Role::SUPER_ADMIN_NAME => '01a132ed-a1d6-48d4-8ab3-ee366b77ee3c'
    ];

    private const array PERMISSIONS = [
        'VIEW_DASHBOARD'          => '01a132ed-a1d6-4a32-a485-18ed67ed70b3',
        'READ_OWN_SESSIONS'       => '01a132ed-a1d6-4c4d-8e5e-bd2532f84c46',
        'DELETE_OWN_SESSIONS'     => '01a132ed-a1d6-47ed-8bc5-e30129d147af',
        'READ_USERS'              => '01a132ed-a1d6-4c39-83d4-497ab8b43d72',
        'INVITE_USERS'            => '01a132ed-a1d6-445b-96f4-cbbd8143855c',
        'MANAGE_USER_INVITATIONS' => '01a132ed-a1d6-40da-8e96-e94d029a37e4',
        'ASSIGN_SUPER_ADMIN'      => '01a132ed-a1d6-4b60-9edd-50b99d83a548',
        'REMOVE_SUPER_ADMIN'      => '01a132ed-a1d6-428b-b1ca-af0eaae52d59',
        'DISABLE_USERS'           => '01a132ed-a1d6-495e-bb28-3d357529701c',
        'ENABLE_USERS'            => '01a132ed-a1d6-4db4-ab1f-cf5a0b838a00',
        'RESTORE_USERS'           => '01a132ed-a1d6-47c0-8666-0ea73a33f336',
        'MANAGE_USER_ROLES'       => '01a132ed-a1d6-4eaa-8634-fd5f26b4344a',
        'READ_SESSIONS'           => '01a132ed-a1d6-44cd-972b-5f54e7784ff8',
        'DELETE_SESSIONS'         => '01a132ed-a1d6-4174-8e53-3202244c4e81',
        'READ_ROLES'              => '01a132ed-a1d6-47d4-bf8b-5e144c2e50e6',
        'CREATE_ROLES'            => '01a132ed-a1d6-4b84-9c40-d8861f927982',
        'UPDATE_ROLES'            => '01a132ed-a1d6-4935-8ab1-6d9863d25bad',
        'DELETE_ROLES'            => '01a132ed-a1d6-4b44-897a-4a965247a786',
        'READ_PERMISSIONS'        => '01a132ed-a1d6-4834-8ca8-f9981c2e7815',
        'MANAGE_ROLE_PERMISSIONS' => '01a132ed-a1d6-4e78-a5e1-ca2f189bdae9'
    ];

    /**
     * Constructs HumanAccountPolicy
     */
    public function __construct(
        private PermissionRepository $permissions,
        private RoleRepository $roles,
        private AuditEvidenceRepository $audit
    ) {
    }

    /**
     * Initializes a new installation under the caller's catalog fence and reservation transaction
     */
    public function initialize(DateTimeImmutable $at, SystemId $actor): void
    {
        $allowed = self::memberPermissions();
        $members = $this->addPermissions($allowed, PermissionTier::ADMIN_SAFE, $at, $actor);
        $admin = $this->addPermissions(
            array_diff_key(self::PERMISSIONS, $allowed),
            PermissionTier::SUPER_ADMIN_ONLY,
            $at,
            $actor
        );
        $this->addRole(self::ROLE_IDS['ROLE_USER'], 'ROLE_USER', $members, $at, $actor);
        $this->addRole(
            self::ROLE_IDS[Role::SUPER_ADMIN_NAME],
            Role::SUPER_ADMIN_NAME,
            [...$members, ...$admin],
            $at,
            $actor
        );
    }

    /**
     * Resolves the exact managed Super Admin definition before admitting assignment
     */
    public function superAdmin(): Role
    {
        return $this->requireRole(Role::SUPER_ADMIN_NAME, self::PERMISSIONS);
    }

    /**
     * Resolves the exact ordinary invitation role, not a caller-selected assignment
     */
    public function ordinaryMember(): Role
    {
        return $this->requireRole('ROLE_USER', self::memberPermissions());
    }

    /**
     * Returns the managed permissions shared by ordinary members and administrators
     *
     * @return array<string, string>
     */
    private static function memberPermissions(): array
    {
        return array_intersect_key(self::PERMISSIONS, array_flip([
            'VIEW_DASHBOARD', 'READ_OWN_SESSIONS', 'DELETE_OWN_SESSIONS'
        ]));
    }

    /**
     * Checks the managed identity, name and full membership
     *
     * @phpstan-param array<string, string> $permissions
     */
    private function requireRole(string $name, array $permissions): Role
    {
        $id = RoleId::fromString(self::ROLE_IDS[$name]);
        $role = $this->roles->getById($id);
        $expected = array_values($permissions);
        $actual = $role === null ? [] : array_map(
            static fn(PermissionId $id): string => $id->toString(),
            $role->getPermissionIds()
        );
        sort($expected);
        sort($actual);
        if (
            $role === null || !$role->getId()->equals($id) || !$role->isManaged()
            || $role->getName()->toString() !== $name || $actual !== $expected
        ) {
            throw new LogicException('Bootstrap policy is unavailable.');
        }

        return $role;
    }

    /**
     * Persists and audits scoped managed permissions
     *
     * @phpstan-param array<string, string> $catalog
     *
     * @return list<PermissionId>
     */
    private function addPermissions(array $catalog, PermissionTier $tier, DateTimeImmutable $at, SystemId $actor): array
    {
        $members = [];
        foreach ($catalog as $name => $uuid) {
            $id = PermissionId::fromString($uuid);
            $permission = Permission::defineManaged($id, PermissionName::fromString($name), $tier, $at);
            $this->permissions->add($permission);
            $this->audit->add(AuditEvidence::record(
                $actor,
                new AuditSubject($id),
                AuditAction::PERMISSION_CREATED,
                $at,
                new AuditPermissionOutcome(null, AuditPermissionState::fromPermission($permission)),
                null
            ));
            $members[] = $id;
        }

        return $members;
    }

    /**
     * Persists and audits one managed role with its actual permission membership
     *
     * @phpstan-param list<PermissionId> $members
     */
    private function addRole(string $uuid, string $name, array $members, DateTimeImmutable $at, SystemId $actor): void
    {
        $id = RoleId::fromString($uuid);
        $role = Role::defineManaged($id, RoleName::fromString($name), $members, $at);
        $this->roles->add($role);
        $this->audit->add(AuditEvidence::record(
            $actor,
            new AuditSubject($id),
            AuditAction::MANAGED_ROLE_CREATED,
            $at,
            new AuditManagedRoleOutcome(new AuditRoleRevisions(null, $role->getRevision()), null, $members),
            null
        ));
    }
}
