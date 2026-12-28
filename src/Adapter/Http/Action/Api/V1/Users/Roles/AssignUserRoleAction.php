<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api\V1\Users\Roles;

use App\Adapter\Http\Account\UserAdministration;
use App\Adapter\Http\Input\RouteId;
use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Responder\Api\V1\Users\Roles\ChangeUserRoleResponder;
use App\Adapter\Security\Access\AccountIdentity;
use Fight\AccessControl\Domain\AccessControl\Role\RoleId;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Application\Attribute\JsonBody;
use Fight\Common\Application\Attribute\Validation;
use Fight\Common\Application\HttpFoundation\HttpMethod;
use ProjectTooling\OpenApi\OpenApiOperation;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Throwable;

/**
 * Class AssignUserRoleAction
 *
 * Admits one confirmed User role assignment or removal.
 */
final readonly class AssignUserRoleAction
{
    /**
     * Constructs AssignUserRoleAction
     */
    public function __construct(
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
    #[Validation(rules: [
        ['field' => 'confirm', 'label' => 'Confirmation', 'rules' => 'required|true'],
        ['field' => 'confirm_super_admin', 'label' => 'Confirm Super Admin', 'rules' => 'type[bool]']
    ])]
    #[IsGranted('PERMISSION_TO:MANAGE_USER_ROLES')]
    #[Route(
        '/api/v1/users/{userId}/roles/{roleId}',
        name: 'account_user_role_put',
        methods: [HttpMethod::PUT]
    )]
    public function handle(
        Request $request,
        string $userId,
        string $roleId,
        #[CurrentUser] AccountIdentity $identity
    ): JsonResponse {
        try {
            $actor = $identity->principal;
            $body = $request->request->all();

            $target = UserId::fromString(RouteId::canonical($userId));
            $role = RoleId::fromString(RouteId::canonical($roleId));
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
