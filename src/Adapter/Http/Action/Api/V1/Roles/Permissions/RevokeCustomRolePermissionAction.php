<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api\V1\Roles\Permissions;

use App\Adapter\Http\Account\AccountCatalogQueries;
use App\Adapter\Http\Account\RoleMutationFailure;
use App\Adapter\Http\Input\RouteId;
use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Responder\Api\V1\Roles\Permissions\ChangeRolePermissionResponder;
use App\Adapter\Security\Access\AccountIdentity;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionId;
use Fight\AccessControl\Domain\AccessControl\Role\Command\RevokePermissionFromCustomRole;
use Fight\AccessControl\Domain\AccessControl\Role\RoleId;
use Fight\AccessControl\Domain\AccessControl\Role\RoleRevision;
use Fight\Common\Application\Attribute\JsonBody;
use Fight\Common\Application\Attribute\Validation;
use Fight\Common\Application\HttpFoundation\HttpMethod;
use Fight\Common\Application\Messaging\Command\CommandBus;
use ProjectTooling\OpenApi\OpenApiOperation;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Throwable;

/**
 * Class RevokeCustomRolePermissionAction
 */
final readonly class RevokeCustomRolePermissionAction
{
    /**
     * Constructs RevokeCustomRolePermissionAction
     */
    public function __construct(
        private CommandBus $commandBus,
        private AccountCatalogQueries $accountCatalogQueries,
        private ChangeRolePermissionResponder $responder
    ) {
    }

    /**
     * Handles one requested custom Role mutation
     */
    #[OpenApiOperation(
        'account_role_revoke',
        'Revoke one eligible permission (%permissions%).',
        ChangeRolePermissionResponder::class,
        AccountWire::BEARER,
        body: ['confirm' => AccountWire::CONFIRMED, 'expected_revision' => AccountWire::ROLE_REVISION]
    )]
    #[JsonBody]
    #[Validation(rules: [
        ['field' => 'expected_revision', 'label' => 'Role revision', 'rules' => 'required|type[string]'],
        ['field' => 'confirm', 'label' => 'Confirmation', 'rules' => 'required|true']
    ])]
    #[IsGranted('PERMISSION_TO:MANAGE_ROLE_PERMISSIONS')]
    #[Route(
        '/api/v1/roles/{roleId}/permissions/{permissionId}',
        name: 'account_role_revoke',
        methods: [HttpMethod::DELETE],
        priority: -10
    )]
    public function handle(
        Request $request,
        string $roleId,
        string $permissionId,
        #[CurrentUser] AccountIdentity $identity
    ): JsonResponse {
        try {
            $actor = $identity->principal;
            $body = $request->request->all();

            $id = RoleId::fromString(RouteId::canonical($roleId));
            $permission = PermissionId::fromString(RouteId::canonical($permissionId));
            $revision = RoleRevision::fromString($body['expected_revision']);
            $changes = $this->accountCatalogQueries->roleHasPermission($id, $revision, $permission);
            $command = new RevokePermissionFromCustomRole(
                $actor->getUserId(),
                $id,
                $permission,
                $revision
            );
            $this->commandBus->execute($command);

            return $this->responder->respond($changes ? $revision->next() : $revision);
        } catch (Throwable $throwable) {
            return $this->responder->respond(RoleMutationFailure::from($throwable));
        }
    }
}
