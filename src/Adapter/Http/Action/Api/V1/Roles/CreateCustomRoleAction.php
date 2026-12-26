<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api\V1\Roles;

use App\Adapter\Http\Account\RoleMutationFailure;
use App\Adapter\Http\Input\Account\AccountAuthInput;
use App\Adapter\Http\Input\Account\CustomRoleInput;
use App\Adapter\Http\Input\Account\JsonBody;
use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Responder\Api\V1\Roles\CreateCustomRoleResponder;
use App\Adapter\Http\Security\Account\ProtectedAccountAccess;
use Fight\AccessControl\Domain\AccessControl\Role\Command\CreateCustomRole;
use Fight\AccessControl\Domain\AccessControl\Role\RoleId;
use Fight\Common\Application\Attribute\Validation;
use Fight\Common\Application\Error\Exception\InvalidInput;
use Fight\Common\Application\Messaging\Command\CommandBus;
use ProjectTooling\OpenApi\OpenApiOperation;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Throwable;

/**
 * Class CreateCustomRoleAction
 */
final readonly class CreateCustomRoleAction
{
    private const string PERMISSION = 'CREATE_ROLES';

    /**
     * Constructs CreateCustomRoleAction
     */
    public function __construct(
        private ProtectedAccountAccess $access,
        private AccountAuthInput $input,
        private CommandBus $commands,
        private CreateCustomRoleResponder $responder
    ) {
    }

    /**
     * Handles one requested custom Role mutation
     */
    #[OpenApiOperation(
        'account_role_create',
        'Create a custom role (%permissions%).',
        CreateCustomRoleResponder::class,
        AccountWire::BEARER,
        body: [
            'name' => [
                'allOf'     => [['$ref' => '#/components/schemas/Fight.AccessControl.RoleName']],
                'minLength' => 6,
                'maxLength' => 255
            ]
        ]
    )]
    #[JsonBody]
    #[Validation(rules: [['field' => 'name', 'label' => 'Role mutation input', 'rules' => 'required']])]
    #[IsGranted('PERMISSION_TO:'.self::PERMISSION)]
    #[Route(
        '/api/v1/roles',
        name: 'account_role_create',
        methods: ['POST'],
        priority: -10
    )]
    public function handle(Request $request): JsonResponse
    {
        try {
            $actor = $this->access->requirePermission(self::PERMISSION);
            $body = $this->input->validatedMutation($request, 'POST', __METHOD__);
            $fields = array_flip(['name']);
            if (count($body) !== count($fields) || array_diff_key($body, $fields) !== []) {
                throw new InvalidInput();
            }

            $id = RoleId::generate();
            $command = new CreateCustomRole($actor->getUserId(), $id, CustomRoleInput::name($body['name']));
            $this->commands->execute($command);

            return $this->responder->respond($id);
        } catch (Throwable $throwable) {
            return $this->responder->respond(RoleMutationFailure::from($throwable));
        }
    }
}
