<?php

declare(strict_types=1);

use App\Application\Account\ManagedAccountPolicy;
use Fight\AccessControl\Application\AccessControl\PasswordResetGrant\Service\PasswordResetRevocationService;
use Fight\AccessControl\Domain\AccessControl\Audit\SystemId;
use Fight\AccessControl\Domain\AccessControl\ManagedPolicy\ManagedPolicy;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionTier;
use Fight\AccessControl\Domain\AccessControl\Role\Role;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $container): void {
    // Account subset of Agent OS cdee9f7d:database/seeds/{roles,permissions}.json.
    $memberPermissions = [
        'VIEW_DASHBOARD'      => '01a132ed-a1d6-4a32-a485-18ed67ed70b3',
        'READ_OWN_SESSIONS'   => '01a132ed-a1d6-4c4d-8e5e-bd2532f84c46',
        'DELETE_OWN_SESSIONS' => '01a132ed-a1d6-47ed-8bc5-e30129d147af'
    ];
    $permissions = $memberPermissions + [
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
    $definitions = [];
    foreach ($permissions as $name => $id) {
        $tier = isset($memberPermissions[$name]) ? PermissionTier::ADMIN_SAFE : PermissionTier::SUPER_ADMIN_ONLY;
        $definitions[] = ['id' => $id, 'name' => $name, 'tier' => $tier->value];
    }
    $container->parameters()->set('account.managed_super_admin_role_id', '01a132ed-a1d6-48d4-8ab3-ee366b77ee3c');

    $services = $container->services();
    $services->defaults()->autowire()->autoconfigure();

    $services->set(ManagedAccountPolicy::class);
    $services->set(ManagedPolicy::class)->factory([ManagedPolicy::class, 'fromArray'])->args([[
        'permissions'               => $definitions,
        'roles'                     => [
            [
                'id'             => '01a132ed-a1d6-4d5a-ba84-55c8cafc8f43',
                'name'           => 'ROLE_USER',
                'permission_ids' => array_values($memberPermissions)
            ],
            [
                'id'             => '%account.managed_super_admin_role_id%',
                'name'           => Role::SUPER_ADMIN_NAME,
                'permission_ids' => array_values($permissions)
            ]
        ],
        'referenced_permission_ids' => []
    ]]);
    // The package factory returns its canonical fixed System identity.
    $services->set(SystemId::class)->factory([SystemId::class, 'generate']);
    $services->set(PasswordResetRevocationService::class);
};
