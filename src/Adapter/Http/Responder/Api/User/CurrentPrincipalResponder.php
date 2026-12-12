<?php

declare(strict_types=1);

namespace App\Adapter\Http\Responder\Api\User;

use App\Adapter\Http\OpenApi\AccountWire;
use Fight\AccessControl\Domain\AccessControl\Authorization\AuthenticatedUserPrincipal;
use Fight\AccessControl\Domain\AccessControl\Authorization\PrincipalPermission;
use Fight\AccessControl\Domain\AccessControl\Authorization\PrincipalRole;
use Fight\AccessControl\Domain\AccessControl\User\Query\UserView;
use ProjectTooling\OpenApi\OpenApiResponse;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * Class CurrentPrincipalResponder
 *
 * Projects only the identity and current authority names used by the browser
 */
final class CurrentPrincipalResponder
{
    /**
     * Sends a non-cacheable view without session identifiers or credentials
     */
    #[OpenApiResponse('account_me', 'Principal', AccountWire::PROTECTED)]
    public function respond(UserView $user, AuthenticatedUserPrincipal $principal): JsonResponse
    {
        $roles = array_map(
            static fn (PrincipalRole $role): string => $role->getName()->toString(),
            $principal->getRoles()
        );
        $permissions = array_map(
            static fn (PrincipalPermission $permission): string => $permission->getName()->toString(),
            $principal->getPermissions()
        );
        sort($roles, SORT_STRING);
        sort($permissions, SORT_STRING);

        return new JsonResponse(['status' => 'success', 'data' => [
            'user_id'     => $user->getUserId()->toString(),
            'email'       => $user->getEmail()->toString(),
            'roles'       => $roles,
            'permissions' => $permissions
        ]], headers: ['Cache-Control' => 'no-store']);
    }
}
