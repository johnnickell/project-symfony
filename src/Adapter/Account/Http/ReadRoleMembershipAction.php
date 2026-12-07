<?php

declare(strict_types=1);

namespace App\Adapter\Account\Http;

use Fight\AccessControl\Domain\AccessControl\Role\Query\GetRoleById;
use Fight\AccessControl\Domain\AccessControl\Role\Query\RoleView;
use Fight\AccessControl\Domain\AccessControl\Role\RoleId;
use Fight\Common\Application\Messaging\Query\QueryBus;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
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
    #[IsGranted('PERMISSION_TO:READ_ROLES')]
    #[IsGranted('PERMISSION_TO:READ_PERMISSIONS')]
    public function handle(Request $request, string $roleId): JsonResponse
    {
        try {
            $this->transport->assertRead($request);
            $this->access->requirePermission('READ_ROLES', 'READ_PERMISSIONS');
            $id = RoleId::fromString(ProtectedAccountAccess::canonicalId($roleId));
            /** @var RoleView $role */
            $role = $this->queries->fetch(new GetRoleById($id));

            return $this->responder->respond($role, membership: $this->references->assignedPermissions($role));
        } catch (Throwable $throwable) {
            return $this->failures->respond($throwable);
        }
    }
}
