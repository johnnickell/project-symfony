<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api\Role;

use App\Adapter\Http\Account\AccountAdministrationCommit;
use App\Adapter\Http\Account\RoleMutationFailure;
use App\Adapter\Http\Input\Account\AccountAuthInput;
use App\Adapter\Http\Input\Account\CustomRoleInput;
use App\Adapter\Http\Input\Account\JsonBody;
use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Responder\Api\Role\RenameCustomRoleResponder;
use App\Adapter\Http\Security\Account\ProtectedAccountAccess;
use Fight\AccessControl\Domain\AccessControl\Role\Command\RenameCustomRole;
use Fight\AccessControl\Domain\AccessControl\Role\Query\GetRoleById;
use Fight\AccessControl\Domain\AccessControl\Role\Query\RoleView;
use Fight\AccessControl\Domain\AccessControl\Role\RoleId;
use Fight\AccessControl\Domain\AccessControl\Role\RoleRevision;
use Fight\Common\Application\Attribute\Validation;
use Fight\Common\Application\Error\Exception\InvalidInput;
use Fight\Common\Application\Error\Exception\ResourceNotFound;
use Fight\Common\Application\Messaging\Query\QueryBus;
use LogicException;
use ProjectTooling\OpenApi\OpenApiOperation;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Throwable;

/**
 * Class RenameCustomRoleAction
 */
final readonly class RenameCustomRoleAction
{
    private const string PERMISSION = 'UPDATE_ROLES';
    private const string METHOD = 'PATCH';

    /**
     * Constructs RenameCustomRoleAction
     */
    public function __construct(
        private ProtectedAccountAccess $access,
        private AccountAuthInput $input,
        private AccountAdministrationCommit $commit,
        private QueryBus $queries,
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
    #[IsGranted('PERMISSION_TO:'.self::PERMISSION)]
    #[JsonBody]
    #[Validation(rules: [['field' => 'expected_revision', 'label' => 'Role mutation input', 'rules' => 'required']])]
    #[Route(
        '/api/v1/roles/{roleId}',
        name: 'account_role_rename',
        methods: [self::METHOD],
        priority: -10
    )]
    public function handle(Request $request, string $roleId): JsonResponse
    {
        try {
            $actor = $this->access->requirePermission(self::PERMISSION);
            $body = $this->input->validatedMutation($request, self::METHOD, __METHOD__);
            $fields = array_flip(['name', 'expected_revision']);
            if (count($body) !== count($fields) || array_diff_key($body, $fields) !== []) {
                throw new InvalidInput();
            }

            $id = RoleId::fromString(ProtectedAccountAccess::canonicalId($roleId));
            $command = new RenameCustomRole(
                $actor->getUserId(),
                $id,
                CustomRoleInput::name($body['name']),
                RoleRevision::fromString($body['expected_revision'])
            );
            $this->commit->execute($actor, self::PERMISSION, $command);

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
            $current = $this->queries->fetch(new GetRoleById($id));
        } catch (ResourceNotFound $resourceNotFound) {
            throw new LogicException('The Role mutation outcome requires reconciliation.', previous: $resourceNotFound);
        }

        if (!$current->getRoleId()->equals($id)) {
            throw new LogicException('The Role query returned an unrelated identity.');
        }

        return $current;
    }
}
