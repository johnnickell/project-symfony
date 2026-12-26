<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api\Role;

use App\Adapter\Http\Account\AccountCatalogQueries;
use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Responder\Api\Role\ReadRoleMembershipResponder;
use App\Adapter\Http\Security\Account\CookieMutationAdmission;
use App\Adapter\Http\Security\Account\ProtectedAccountAccess;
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
    private const string READ_ROLES = 'READ_ROLES';
    private const string READ_PERMISSIONS = 'READ_PERMISSIONS';

    /**
     * Constructs ReadRoleMembershipAction
     */
    public function __construct(
        private CookieMutationAdmission $transport,
        private ProtectedAccountAccess $access,
        private QueryBus $queries,
        private AccountCatalogQueries $accountCatalogQueries,
        private ReadRoleMembershipResponder $responder
    ) {
    }

    /**
     * Requires both read permissions before querying for membership
     */
    #[OpenApiOperation(
        'account_role_membership',
        'Read actual assigned permissions (%permissions%).',
        ReadRoleMembershipResponder::class,
        AccountWire::BEARER
    )]
    #[IsGranted('PERMISSION_TO:'.self::READ_ROLES)]
    #[IsGranted('PERMISSION_TO:'.self::READ_PERMISSIONS)]
    #[Route('/api/v1/roles/{roleId}/permissions', name: 'account_role_membership', methods: ['GET'])]
    public function handle(Request $request, string $roleId): JsonResponse
    {
        try {
            $this->transport->assertRead($request);
            $this->access->requirePermission(
                self::READ_ROLES,
                self::READ_PERMISSIONS
            );
            $id = RoleId::fromString(ProtectedAccountAccess::canonicalId($roleId));
            /** @var RoleView $role */
            $role = $this->queries->fetch(new GetRoleById($id));

            return $this->responder->respond($role, $this->accountCatalogQueries->assignedPermissions($role));
        } catch (Throwable $throwable) {
            return $this->responder->respond($throwable);
        }
    }
}
