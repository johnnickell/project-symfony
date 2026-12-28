<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api\V1\Roles;

use App\Adapter\Http\Account\RoleMutationFailure;
use App\Adapter\Http\Input\RouteId;
use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Responder\Api\V1\Roles\RenameCustomRoleResponder;
use App\Adapter\Security\Access\AccountIdentity;
use Fight\AccessControl\Domain\AccessControl\Role\Command\RenameCustomRole;
use Fight\AccessControl\Domain\AccessControl\Role\Query\GetRoleById;
use Fight\AccessControl\Domain\AccessControl\Role\Query\RoleView;
use Fight\AccessControl\Domain\AccessControl\Role\RoleId;
use Fight\AccessControl\Domain\AccessControl\Role\RoleName;
use Fight\AccessControl\Domain\AccessControl\Role\RoleRevision;
use Fight\Common\Application\Attribute\JsonBody;
use Fight\Common\Application\Attribute\Validation;
use Fight\Common\Application\Error\Exception\ResourceNotFound;
use Fight\Common\Application\HttpFoundation\HttpMethod;
use Fight\Common\Application\Messaging\Command\CommandBus;
use Fight\Common\Application\Messaging\Query\QueryBus;
use LogicException;
use ProjectTooling\OpenApi\OpenApiOperation;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Throwable;

/**
 * Class RenameCustomRoleAction
 */
final readonly class RenameCustomRoleAction
{
    /**
     * Constructs RenameCustomRoleAction
     */
    public function __construct(
        private CommandBus $commandBus,
        private QueryBus $queryBus,
        private RenameCustomRoleResponder $responder
    ) {
    }

    /**
     * Handles one requested custom Role mutation
     */
    #[OpenApiOperation(
        'account_role_rename',
        'Rename a custom role at its displayed revision (%permissions%).',
        RenameCustomRoleResponder::class,
        AccountWire::BEARER,
        body: [
            'name'              => [
                'allOf'     => [['$ref' => '#/components/schemas/Fight.AccessControl.RoleName']],
                'minLength' => 6,
                'maxLength' => 255
            ],
            'expected_revision' => ['$ref' => '#/components/schemas/Fight.AccessControl.RoleRevision']
        ]
    )]
    #[JsonBody]
    #[Validation(rules: [
        ['field' => 'name', 'label' => 'Role name', 'rules' => 'required|type[string]|max_length[255]'],
        ['field' => 'expected_revision', 'label' => 'Role revision', 'rules' => 'required|type[string]']
    ])]
    #[IsGranted('PERMISSION_TO:UPDATE_ROLES')]
    #[Route(
        '/api/v1/roles/{roleId}',
        name: 'account_role_rename',
        methods: [HttpMethod::PATCH],
        priority: -10
    )]
    public function handle(Request $request, string $roleId, #[CurrentUser] AccountIdentity $identity): JsonResponse
    {
        try {
            $actor = $identity->principal;
            /** @var array{name: string, expected_revision: string} $body */
            $body = $request->request->all();

            $id = RoleId::fromString(RouteId::canonical($roleId));
            $command = new RenameCustomRole(
                $actor->getUserId(),
                $id,
                RoleName::fromString($body['name']),
                RoleRevision::fromString($body['expected_revision'])
            );
            $this->commandBus->execute($command);

            return $this->responder->respond($this->readRenamedRole($id));
        } catch (Throwable $throwable) {
            return $this->responder->respond(RoleMutationFailure::from($throwable));
        }
    }

    /**
     * Returns the current safe Role, or a reconciliation failure if the committed outcome cannot be read
     */
    private function readRenamedRole(RoleId $id): RoleView
    {
        try {
            /** @var RoleView $current */
            $current = $this->queryBus->fetch(new GetRoleById($id));
        } catch (ResourceNotFound $resourceNotFound) {
            throw new LogicException('The Role mutation outcome requires reconciliation.', previous: $resourceNotFound);
        }

        if (!$current->getRoleId()->equals($id)) {
            throw new LogicException('The Role query returned an unrelated identity.');
        }

        return $current;
    }
}
