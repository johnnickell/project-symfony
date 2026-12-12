<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api\Role;

use App\Adapter\Http\Account\AccountAdministrationCommit;
use App\Adapter\Http\Account\RoleMutationFailure;
use App\Adapter\Http\Input\Account\AccountAuthInput;
use App\Adapter\Http\Input\Account\JsonBody;
use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Responder\Api\Role\RemoveCustomRoleResponder;
use App\Adapter\Http\Security\Account\ProtectedAccountAccess;
use Fight\AccessControl\Domain\AccessControl\Role\Command\RemoveCustomRole;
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
 * Class RemoveCustomRoleAction
 */
final readonly class RemoveCustomRoleAction
{
    private const string PERMISSION = 'DELETE_ROLES';
    private const string METHOD = 'DELETE';

    /**
     * Constructs RemoveCustomRoleAction
     */
    public function __construct(
        private ProtectedAccountAccess $access,
        private AccountAuthInput $input,
        private AccountAdministrationCommit $commit,
        private RemoveCustomRoleResponder $responder
    ) {
    }

    /**
     * Handles one requested custom Role mutation
     */
    #[OpenApiOperation(
        'account_role_remove',
        'Remove an unassigned custom role at its displayed revision (%permissions%).',
        RemoveCustomRoleResponder::class,
        AccountWire::BEARER,
        body: [
            'expected_revision' => ['$ref' => '#/components/schemas/Fight.AccessControl.RoleRevision'],
            'confirm'           => AccountWire::CONFIRMED
        ]
    )]
    #[IsGranted('PERMISSION_TO:'.self::PERMISSION)]
    #[JsonBody]
    #[Validation(rules: [['field' => 'expected_revision', 'label' => 'Role mutation input', 'rules' => 'required']])]
    #[Route(
        '/api/v1/roles/{roleId}',
        name: 'account_role_remove',
        methods: [self::METHOD],
        priority: -10
    )]
    public function handle(Request $request, string $roleId): JsonResponse
    {
        try {
            $actor = $this->access->requirePermission(self::PERMISSION);
            $body = $this->input->validatedMutation($request, self::METHOD, __METHOD__);
            $fields = array_flip(['expected_revision', 'confirm']);
            if (
                count($body) !== count($fields) || array_diff_key($body, $fields) !== []
                || ($body['confirm'] ?? null) !== true
            ) {
                throw new InvalidInput();
            }

            $id = RoleId::fromString(ProtectedAccountAccess::canonicalId($roleId));
            $command = new RemoveCustomRole(
                $actor->getUserId(),
                $id,
                RoleRevision::fromString($body['expected_revision'])
            );
            $this->commit->execute($actor, self::PERMISSION, $command);

            return $this->responder->respond(null);
        } catch (Throwable $throwable) {
            return $this->responder->respond(RoleMutationFailure::from($throwable));
        }
    }
}
