<?php

declare(strict_types=1);

namespace App\Adapter\Http\Responder\Api;

use App\Adapter\Http\OpenApi\AccountWire;
use DateTimeZone;
use Fight\AccessControl\Domain\AccessControl\Permission\Query\PermissionView;
use Fight\AccessControl\Domain\AccessControl\Role\Query\RoleView;
use Fight\AccessControl\Domain\AccessControl\Role\RoleId;
use Fight\AccessControl\Domain\AccessControl\User\Query\UserView;
use Fight\Common\Domain\Repository\ResultSet;
use ProjectTooling\OpenApi\OpenApiResponse;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * Class AccountCatalogResponder
 *
 * Projects only the packed client's safe catalog fields.
 */
final class AccountCatalogResponder
{
    /**
     * Returns a page, one detail, Role membership, or the identity of a newly created Role
     *
     * @param ResultSet<UserView|RoleView|PermissionView>|UserView|RoleView|PermissionView|RoleId $view
     * @param array<string, RoleView> $roles
     * @param list<PermissionView>|null $membership
     */
    #[OpenApiResponse('account_role_membership', 'Membership', AccountWire::TARGET)]
    #[OpenApiResponse('account_list_users', 'UserPage', AccountWire::PROTECTED)]
    #[OpenApiResponse('account_read_users', 'User', AccountWire::TARGET)]
    #[OpenApiResponse('account_list_roles', 'RolePage', AccountWire::PROTECTED)]
    #[OpenApiResponse('account_read_roles', 'Role', AccountWire::TARGET)]
    #[OpenApiResponse('account_list_permissions', 'PermissionPage', AccountWire::PROTECTED)]
    #[OpenApiResponse('account_read_permissions', 'Permission', AccountWire::TARGET)]
    #[OpenApiResponse(
        'account_role_create',
        'RoleCreated',
        AccountWire::MUTATE,
        status: 201,
        special: [409 => AccountWire::ROLE_CONFLICT]
    )]
    #[OpenApiResponse(
        'account_role_rename',
        'Role',
        [...AccountWire::MUTATE, 404],
        special: [409 => AccountWire::ROLE_CONFLICT]
    )]
    public function respond(
        ResultSet|UserView|RoleView|PermissionView|RoleId $view,
        array $roles = [],
        ?array $membership = null
    ): JsonResponse {
        if ($view instanceof RoleId) {
            return new JsonResponse(
                ['status' => 'success', 'data' => ['role_id' => $view->toString()]],
                201,
                ['Cache-Control' => 'no-store']
            );
        }

        if ($view instanceof ResultSet) {
            $records = [];
            foreach ($view as $record) {
                $records[] = self::record($record, $roles);
            }

            $data = [
                'page'          => $view->page(),
                'per_page'      => $view->perPage(),
                'total_pages'   => $view->totalPages(),
                'total_records' => $view->totalRecords(),
                'records'       => $records
            ];
        } elseif ($view instanceof RoleView && $membership !== null) {
            $data = [
                'role_id'     => $view->getRoleId()->toString(),
                'revision'    => $view->getRevision()->toString(),
                'permissions' => array_map(self::permission(...), $membership)
            ];
        } else {
            $data = self::record($view, $roles);
        }

        return new JsonResponse(['status' => 'success', 'data' => $data], headers: ['Cache-Control' => 'no-store']);
    }

    /**
     * Maps one safe View; User role labels intentionally exclude IDs and membership
     *
     * @phpstan-param array<string, RoleView> $roles
     *
     * @return array<string, mixed>
     */
    private static function record(UserView|RoleView|PermissionView $view, array $roles): array
    {
        if ($view instanceof RoleView) {
            return [
                'role_id'  => $view->getRoleId()->toString(),
                'name'     => $view->getName()->toString(),
                'managed'  => $view->isManaged(),
                'revision' => $view->getRevision()->toString()
            ];
        }

        if ($view instanceof PermissionView) {
            return self::permission($view);
        }

        $labels = [];
        foreach ($view->getRoleIds() as $roleId) {
            $role = $roles[$roleId->toString()];
            $name = $role->getName()->toString();
            $labels[$name] = ['name' => $name, 'managed' => $role->isManaged()];
        }

        ksort($labels, SORT_STRING);
        $utc = new DateTimeZone('UTC');

        return [
            'user_id'    => $view->getUserId()->toString(),
            'email'      => $view->getEmail()->canonical(),
            'state'      => $view->getState()->value,
            'roles'      => array_values($labels),
            'created_at' => $view->getCreatedAt()->setTimezone($utc)->format(DATE_ATOM),
            'updated_at' => $view->getUpdatedAt()->setTimezone($utc)->format(DATE_ATOM)
        ];
    }

    /**
     * Maps the permission definition without timestamps or grant internals
     *
     * @return array{permission_id: string, name: string, tier: string, managed: bool}
     */
    private static function permission(PermissionView $permission): array
    {
        return [
            'permission_id' => $permission->getPermissionId()->toString(),
            'name'          => $permission->getName()->toString(),
            'tier'          => $permission->getTier()->value,
            'managed'       => $permission->isManaged()
        ];
    }
}
