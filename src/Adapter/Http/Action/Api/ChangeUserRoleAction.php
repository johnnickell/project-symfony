<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api;

use App\Adapter\Http\Account\UserAdministration;
use App\Adapter\Http\Input\Account\AccountAuthInput;
use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Responder\Api\SessionResponder;
use App\Adapter\Http\Security\Account\ProtectedAccountAccess;
use Fight\AccessControl\Application\AccessControl\Authorization\Attribute\RequiresPermission;
use Fight\AccessControl\Domain\AccessControl\Role\RoleId;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Application\Error\Exception\InvalidInput;
use ProjectTooling\OpenApi\OpenApiOperation;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Throwable;

/**
 * Class ChangeUserRoleAction
 *
 * Admits one confirmed User role assignment or removal.
 */
final readonly class ChangeUserRoleAction
{
    private const string PERMISSION = 'MANAGE_USER_ROLES';

    /**
     * Constructs ChangeUserRoleAction
     */
    public function __construct(
        private ProtectedAccountAccess $access,
        private AccountAuthInput $input,
        private UserAdministration $administration,
        private SessionResponder $responder
    ) {
    }

    /**
     * Validates exact intent without accepting an actor or extra authority from the request
     */
    #[OpenApiOperation(
        'account_user_role_put',
        'Assign a role (MANAGE_USER_ROLES); elevation needs ASSIGN_SUPER_ADMIN and confirmation.',
        SessionResponder::class,
        AccountWire::BEARER,
        body: ['confirm' => AccountWire::CONFIRMED, 'confirm_super_admin' => ['type' => 'boolean']],
        required: ['confirm']
    )]
    #[OpenApiOperation(
        'account_user_role_delete',
        'Remove an eligible assignment (MANAGE_USER_ROLES); managed Super Admin removal is unavailable.',
        SessionResponder::class,
        AccountWire::BEARER,
        body: ['confirm' => AccountWire::CONFIRMED]
    )]
    #[RequiresPermission(self::PERMISSION)]
    #[IsGranted('PERMISSION_TO:'.self::PERMISSION)]
    #[Route(
        '/api/v1/users/{userId}/roles/{roleId}',
        name: 'account_user_role_put',
        defaults: ['assign' => true],
        methods: ['PUT']
    )]
    #[Route(
        '/api/v1/users/{userId}/roles/{roleId}',
        name: 'account_user_role_delete',
        defaults: ['assign' => false],
        methods: ['DELETE']
    )]
    public function handle(Request $request, string $userId, string $roleId, bool $assign): JsonResponse
    {
        try {
            $actor = $this->access->requirePermission('MANAGE_USER_ROLES');
            $body = get_object_vars($this->input->protectedMutation($request, $assign ? 'PUT' : 'DELETE'));
            $allowed = $assign ? ['confirm', 'confirm_super_admin'] : ['confirm'];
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
                $assign,
                $body['confirm_super_admin'] ?? false
            );

            return $this->responder->respond(null);
        } catch (Throwable $throwable) {
            return $this->responder->respond($throwable);
        }
    }
}
