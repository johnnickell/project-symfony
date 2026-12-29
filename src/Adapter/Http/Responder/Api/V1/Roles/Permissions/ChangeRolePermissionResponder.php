<?php

declare(strict_types=1);

namespace App\Adapter\Http\Responder\Api\V1\Roles\Permissions;

use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Response\AccountResponse;
use Fight\AccessControl\Domain\AccessControl\Role\RoleRevision;
use ProjectTooling\OpenApi\OpenApiResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Throwable;

/**
 * Class ChangeRolePermissionResponder
 */
final readonly class ChangeRolePermissionResponder
{
    /**
     * Constructs ChangeRolePermissionResponder
     */
    public function __construct(private AccountResponse $failures)
    {
    }

    /**
     * Returns the result without exposing internal errors
     */
    #[OpenApiResponse(
        'account_role_grant',
        ['revision' => AccountWire::ROLE_REVISION],
        [...AccountWire::MUTATE, 404],
        special: [409 => AccountWire::ROLE_CONFLICT]
    )]
    #[OpenApiResponse(
        'account_role_revoke',
        ['revision' => AccountWire::ROLE_REVISION],
        [...AccountWire::MUTATE, 404],
        special: [409 => AccountWire::ROLE_CONFLICT]
    )]
    public function respond(RoleRevision|Throwable $result): JsonResponse
    {
        if ($result instanceof Throwable) {
            return $this->failures->failure($result);
        }

        return $this->failures->acknowledge(['revision' => $result->toString()]);
    }
}
