<?php

declare(strict_types=1);

namespace App\Adapter\Account\Http;

use Fight\AccessControl\Domain\AccessControl\Role\RoleId;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Application\Error\Exception\InvalidInput;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Throwable;

/**
 * Class ChangeUserRoleAction
 *
 * Admits one confirmed User role assignment or removal.
 */
final readonly class ChangeUserRoleAction
{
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
    #[IsGranted('PERMISSION_TO:MANAGE_USER_ROLES')]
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
