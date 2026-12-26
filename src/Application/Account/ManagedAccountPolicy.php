<?php

declare(strict_types=1);

namespace App\Application\Account;

use Fight\AccessControl\Domain\AccessControl\ManagedPolicy\ManagedPermissionDefinition;
use Fight\AccessControl\Domain\AccessControl\ManagedPolicy\ManagedPolicy;
use Fight\AccessControl\Domain\AccessControl\ManagedPolicy\ManagedRoleDefinition;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionId;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionName;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionTier;
use Fight\AccessControl\Domain\AccessControl\Role\Role;
use Fight\AccessControl\Domain\AccessControl\Role\RoleId;
use Fight\AccessControl\Domain\AccessControl\Role\RoleName;
use Fight\AccessControl\Domain\AccessControl\Role\RoleRepository;
use LogicException;

/**
 * Class ManagedAccountPolicy
 *
 * Defines the installed human account policy and resolves its existing managed roles
 */
final readonly class ManagedAccountPolicy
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
     * Constructs ManagedAccountPolicy
     */
    public function __construct(private RoleRepository $roleRepository)
    {
    }

    /**
     * Returns the installed definitions to the shared bootstrap handler
     */
    public static function definition(): ManagedPolicy
    {
        $memberPermissions = self::memberPermissions();
        $permissions = [];
        foreach (self::PERMISSIONS as $permissionName => $permissionId) {
            $isMemberPermission = isset($memberPermissions[$permissionName]);
            $permissions[] = new ManagedPermissionDefinition(
                PermissionId::fromString($permissionId),
                PermissionName::fromString($permissionName),
                $isMemberPermission ? PermissionTier::ADMIN_SAFE : PermissionTier::SUPER_ADMIN_ONLY
            );
        }

        return new ManagedPolicy($permissions, [
            new ManagedRoleDefinition(
                RoleId::fromString(self::ROLE_IDS['ROLE_USER']),
                RoleName::fromString('ROLE_USER'),
                array_map(PermissionId::fromString(...), array_values($memberPermissions))
            ),
            new ManagedRoleDefinition(
                RoleId::fromString(self::ROLE_IDS[Role::SUPER_ADMIN_NAME]),
                RoleName::fromString(Role::SUPER_ADMIN_NAME),
                array_map(PermissionId::fromString(...), array_values(self::PERMISSIONS))
            )
        ]);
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
    private function requireRole(string $roleName, array $permissions): Role
    {
        $roleId = RoleId::fromString(self::ROLE_IDS[$roleName]);
        $role = $this->roleRepository->getById($roleId);
        $expectedPermissionIds = array_values($permissions);
        $currentPermissionIds = $role === null ? [] : array_map(
            static fn(PermissionId $permissionId): string => $permissionId->toString(),
            $role->getPermissionIds()
        );
        sort($expectedPermissionIds);
        sort($currentPermissionIds);
        if (
            $role === null || !$role->getId()->equals($roleId) || !$role->isManaged()
            || $role->getName()->toString() !== $roleName || $currentPermissionIds !== $expectedPermissionIds
        ) {
            throw new LogicException('Bootstrap policy is unavailable.');
        }

        return $role;
    }
}
