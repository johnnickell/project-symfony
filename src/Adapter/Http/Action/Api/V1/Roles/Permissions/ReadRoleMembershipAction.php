<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api\V1\Roles\Permissions;

use App\Adapter\Http\Account\AccountCatalogQueries;
use App\Adapter\Http\Input\RouteId;
use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Responder\Api\V1\Roles\Permissions\ReadRoleMembershipResponder;
use Fight\AccessControl\Domain\AccessControl\Role\Query\GetRoleById;
use Fight\AccessControl\Domain\AccessControl\Role\Query\RoleView;
use Fight\AccessControl\Domain\AccessControl\Role\RoleId;
use Fight\Common\Application\HttpFoundation\HttpMethod;
use Fight\Common\Application\Messaging\Query\QueryBus;
use ProjectTooling\OpenApi\OpenApiOperation;
use Symfony\Component\HttpFoundation\JsonResponse;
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
        private QueryBus $queryBus,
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
    #[IsGranted('PERMISSION_TO:READ_ROLES')]
    #[IsGranted('PERMISSION_TO:READ_PERMISSIONS')]
    #[Route('/api/v1/roles/{roleId}/permissions', name: 'account_role_membership', methods: [HttpMethod::GET])]
    public function handle(string $roleId): JsonResponse
    {
        try {
            $id = RoleId::fromString(RouteId::canonical($roleId));
            /** @var RoleView $role */
            $role = $this->queryBus->fetch(new GetRoleById($id));

            return $this->responder->respond($role, $this->accountCatalogQueries->assignedPermissions($role));
        } catch (Throwable $throwable) {
            return $this->responder->respond($throwable);
        }
    }
}
