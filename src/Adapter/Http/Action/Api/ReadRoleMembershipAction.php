<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api;

use App\Adapter\Http\Account\AccountCatalog;
use App\Adapter\Http\Account\AccountCatalogReferences;
use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Responder\Api\AccountCatalogResponder;
use App\Adapter\Http\Responder\Api\SessionResponder;
use App\Adapter\Http\Security\Account\CookieMutationAdmission;
use App\Adapter\Http\Security\Account\ProtectedAccountAccess;
use Fight\AccessControl\Application\AccessControl\Authorization\Attribute\RequiresPermission;
use Fight\AccessControl\Domain\AccessControl\Role\Query\GetRoleById;
use Fight\AccessControl\Domain\AccessControl\Role\Query\RoleView;
use Fight\AccessControl\Domain\AccessControl\Role\RoleId;
use Fight\Common\Application\Messaging\Query\QueryBus;
use ProjectTooling\OpenApi\OpenApiOperation;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Throwable;

/**
 * Class ReadRoleMembershipAction
 *
 * Reads actual stored assignments rather than available permissions.
 */
final readonly class ReadRoleMembershipAction
{
    /**
     * Constructs ReadRoleMembershipAction
     */
    public function __construct(
        private CookieMutationAdmission $transport,
        private ProtectedAccountAccess $access,
        private QueryBus $queries,
        private AccountCatalogReferences $references,
        private AccountCatalogResponder $responder,
        private SessionResponder $failures
    ) {
    }

    /**
     * Requires both read permissions before querying for membership
     */
    #[OpenApiOperation(
        'account_role_membership',
        'Read actual assigned permissions (READ_ROLES and READ_PERMISSIONS).',
        AccountCatalogResponder::class,
        AccountWire::BEARER
    )]
    #[RequiresPermission(AccountCatalog::READ_PERMISSIONS['roles'])]
    #[RequiresPermission(AccountCatalog::READ_PERMISSIONS['permissions'])]
    #[IsGranted('PERMISSION_TO:'.AccountCatalog::READ_PERMISSIONS['roles'])]
    #[IsGranted('PERMISSION_TO:'.AccountCatalog::READ_PERMISSIONS['permissions'])]
    #[Route('/api/v1/roles/{roleId}/permissions', name: 'account_role_membership', methods: ['GET'])]
    public function handle(Request $request, string $roleId): JsonResponse
    {
        try {
            $this->transport->assertRead($request);
            $this->access->requirePermission(
                AccountCatalog::ROLES->permission(),
                AccountCatalog::PERMISSIONS->permission()
            );
            $id = RoleId::fromString(ProtectedAccountAccess::canonicalId($roleId));
            /** @var RoleView $role */
            $role = $this->queries->fetch(new GetRoleById($id));

            return $this->responder->respond($role, membership: $this->references->assignedPermissions($role));
        } catch (Throwable $throwable) {
            return $this->failures->respond($throwable);
        }
    }
}
