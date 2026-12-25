<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api\Role;

use App\Adapter\Http\Account\AccountAdministrationCommit;
use App\Adapter\Http\Account\AccountCatalogQueries;
use App\Adapter\Http\Account\RoleMutationFailure;
use App\Adapter\Http\Input\Account\AccountAuthInput;
use App\Adapter\Http\Input\Account\JsonBody;
use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Responder\Api\Role\RevokeCustomRolePermissionResponder;
use App\Adapter\Http\Security\Account\ProtectedAccountAccess;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionId;
use Fight\AccessControl\Domain\AccessControl\Role\Command\RevokePermissionFromCustomRole;
use Fight\AccessControl\Domain\AccessControl\Role\RoleId;
use Fight\AccessControl\Domain\AccessControl\Role\RoleRevision;
use Fight\Common\Application\Attribute\Validation;
use Fight\Common\Application\Error\Exception\InvalidInput;
use ProjectTooling\OpenApi\OpenApiOperation;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Throwable;

/**
 * Class RevokeCustomRolePermissionAction
 */
final readonly class RevokeCustomRolePermissionAction
{
    private const string PERMISSION = 'MANAGE_ROLE_PERMISSIONS';
    private const string METHOD = 'DELETE';

    /**
     * Constructs RevokeCustomRolePermissionAction
     */
    public function __construct(
        private ProtectedAccountAccess $access,
        private AccountAuthInput $input,
        private AccountAdministrationCommit $commit,
        private AccountCatalogQueries $accountCatalogQueries,
        private RevokeCustomRolePermissionResponder $responder
    ) {
    }

    /**
     * Handles one requested custom Role mutation
     */
    #[OpenApiOperation(
        'account_role_revoke',
        'Revoke one eligible permission (%permissions%).',
        RevokeCustomRolePermissionResponder::class,
        AccountWire::BEARER,
        body: ['confirm' => AccountWire::CONFIRMED, 'expected_revision' => AccountWire::ROLE_REVISION]
    )]
    #[JsonBody]
    #[Validation(rules: [
        ['field' => 'confirm', 'label' => 'Role mutation input', 'rules' => 'required'],
        ['field' => 'expected_revision', 'label' => 'Role revision', 'rules' => 'required']
    ])]
    #[IsGranted('PERMISSION_TO:'.self::PERMISSION)]
    #[Route(
        '/api/v1/roles/{roleId}/permissions/{permissionId}',
        name: 'account_role_revoke',
        methods: [self::METHOD],
        priority: -10
    )]
    public function handle(Request $request, string $roleId, string $permissionId): JsonResponse
    {
        try {
            $actor = $this->access->requirePermission(self::PERMISSION);
            $body = $this->input->validatedMutation($request, self::METHOD, __METHOD__);
            $fields = array_flip(['confirm', 'expected_revision']);
            if (
                count($body) !== count($fields) || array_diff_key($body, $fields) !== []
                || ($body['confirm'] ?? null) !== true
            ) {
                throw new InvalidInput();
            }

            $id = RoleId::fromString(ProtectedAccountAccess::canonicalId($roleId));
            $permission = PermissionId::fromString(ProtectedAccountAccess::canonicalId($permissionId));
            $revision = RoleRevision::fromString($body['expected_revision']);
            $changes = $this->accountCatalogQueries->roleHasPermission($id, $revision, $permission);
            $command = new RevokePermissionFromCustomRole(
                $actor->getUserId(),
                $id,
                $permission,
                $revision
            );
            $this->commit->execute($actor, self::PERMISSION, $command);

            return $this->responder->respond($changes ? $revision->next() : $revision);
        } catch (Throwable $throwable) {
            return $this->responder->respond(RoleMutationFailure::from($throwable));
        }
    }
}
