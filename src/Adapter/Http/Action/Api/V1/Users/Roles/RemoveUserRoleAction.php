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
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Throwable;

/**
 * Class RemoveUserRoleAction
 *
 * Admits one confirmed User role assignment or removal.
 */
final readonly class RemoveUserRoleAction
{
    /**
     * Constructs RemoveUserRoleAction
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
        'account_user_role_delete',
        'Remove an eligible assignment (%permissions%); managed Super Admin removal is unavailable.',
        ChangeUserRoleResponder::class,
        AccountWire::BEARER,
        body: ['confirm' => AccountWire::CONFIRMED]
    )]
    #[JsonBody]
    #[Validation(rules: [['field' => 'confirm', 'label' => 'Confirmation', 'rules' => 'required|true']])]
    #[IsGranted('PERMISSION_TO:MANAGE_USER_ROLES')]
    #[Route(
        '/api/v1/users/{userId}/roles/{roleId}',
        name: 'account_user_role_delete',
        methods: [HttpMethod::DELETE]
    )]
    public function handle(string $userId, string $roleId, #[CurrentUser] AccountIdentity $identity): JsonResponse
    {
        try {
            $actor = $identity->principal;

            $target = UserId::fromString(RouteId::canonical($userId));
            $role = RoleId::fromString(RouteId::canonical($roleId));
            $this->administration->changeAssignment(
                $actor,
                $target,
                $role,
                false,
                false
            );

            return $this->responder->respond(null);
        } catch (Throwable $throwable) {
            return $this->responder->respond($throwable);
        }
    }
}
