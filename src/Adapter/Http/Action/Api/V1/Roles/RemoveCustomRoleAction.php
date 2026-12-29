<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api\V1\Roles;

use App\Adapter\Http\Account\RoleMutationFailure;
use App\Adapter\Http\Input\RouteId;
use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Responder\Api\V1\Roles\RemoveCustomRoleResponder;
use App\Adapter\Security\Access\AccountIdentity;
use Fight\AccessControl\Domain\AccessControl\Role\Command\RemoveCustomRole;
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
 * Class RemoveCustomRoleAction
 */
final readonly class RemoveCustomRoleAction
{
    /**
     * Constructs RemoveCustomRoleAction
     */
    public function __construct(
        private CommandBus $commandBus,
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
    #[JsonBody]
    #[Validation(rules: [
        ['field' => 'expected_revision', 'label' => 'Role revision', 'rules' => 'required|type[string]'],
        ['field' => 'confirm', 'label' => 'Confirmation', 'rules' => 'required|true']
    ])]
    #[IsGranted('PERMISSION_TO:DELETE_ROLES')]
    #[Route(
        '/api/v1/roles/{roleId}',
        name: 'account_role_remove',
        methods: [HttpMethod::DELETE],
        priority: -10
    )]
    public function handle(Request $request, string $roleId, #[CurrentUser] AccountIdentity $identity): JsonResponse
    {
        try {
            $actor = $identity->principal;
            $body = $request->request->all();

            $id = RoleId::fromString(RouteId::canonical($roleId));
            $command = new RemoveCustomRole(
                $actor->getUserId(),
                $id,
                RoleRevision::fromString($body['expected_revision'])
            );
            $this->commandBus->execute($command);

            return $this->responder->respond(null);
        } catch (Throwable $throwable) {
            return $this->responder->respond(RoleMutationFailure::from($throwable));
        }
    }
}
