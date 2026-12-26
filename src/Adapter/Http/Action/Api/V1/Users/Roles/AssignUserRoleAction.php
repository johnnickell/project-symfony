<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api\V1\Users\Roles;

use App\Adapter\Http\Account\UserAdministration;
use App\Adapter\Http\Input\Account\AccountAuthInput;
use App\Adapter\Http\Input\Account\JsonBody;
use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Responder\Api\V1\Users\Roles\ChangeUserRoleResponder;
use App\Adapter\Http\Security\Account\ProtectedAccountAccess;
use Fight\AccessControl\Domain\AccessControl\Role\RoleId;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Application\Attribute\Validation;
use Fight\Common\Application\Error\Exception\InvalidInput;
use ProjectTooling\OpenApi\OpenApiOperation;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Throwable;

/**
 * Class AssignUserRoleAction
 *
 * Admits one confirmed User role assignment or removal.
 */
final readonly class AssignUserRoleAction
{
    private const string PERMISSION = 'MANAGE_USER_ROLES';

    /**
     * Constructs AssignUserRoleAction
     */
    public function __construct(
        private ProtectedAccountAccess $access,
        private AccountAuthInput $input,
        private UserAdministration $administration,
        private ChangeUserRoleResponder $responder
    ) {
    }

    /**
     * Validates exact intent without accepting an actor or extra authority from the request
     */
    #[OpenApiOperation(
        'account_user_role_put',
        'Assign a role (%permissions%); elevation needs ASSIGN_SUPER_ADMIN and confirmation.',
        ChangeUserRoleResponder::class,
        AccountWire::BEARER,
        body: ['confirm' => AccountWire::CONFIRMED, 'confirm_super_admin' => ['type' => 'boolean']],
        required: ['confirm']
    )]
    #[JsonBody]
    #[Validation(rules: [['field' => 'confirm', 'label' => 'Confirmation', 'rules' => 'required']])]
    #[IsGranted('PERMISSION_TO:'.self::PERMISSION)]
    #[Route(
        '/api/v1/users/{userId}/roles/{roleId}',
        name: 'account_user_role_put',
        methods: ['PUT']
    )]
    public function handle(Request $request, string $userId, string $roleId): JsonResponse
    {
        try {
            $actor = $this->access->requirePermission(self::PERMISSION);
            $body = $this->input->validatedMutation($request, 'PUT', __METHOD__);
            $allowed = ['confirm', 'confirm_super_admin'];
            if (
                ($body['confirm'] ?? null) !== true || array_diff_key($body, array_flip($allowed)) !== []
                || (array_key_exists('confirm_super_admin', $body) && !is_bool($body['confirm_super_admin']))
            ) {
                throw new InvalidInput();
            }

            $target = UserId::fromString(ProtectedAccountAccess::canonicalId($userId));
            $role = RoleId::fromString(ProtectedAccountAccess::canonicalId($roleId));
            $this->administration->changeAssignment(
                $actor,
                $target,
                $role,
                true,
                $body['confirm_super_admin'] ?? false
            );

            return $this->responder->respond(null);
        } catch (Throwable $throwable) {
            return $this->responder->respond($throwable);
        }
    }
}
