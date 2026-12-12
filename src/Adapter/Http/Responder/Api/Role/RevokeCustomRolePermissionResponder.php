<?php

declare(strict_types=1);

namespace App\Adapter\Http\Responder\Api\Role;

use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Response\AccountResponse;
use ProjectTooling\OpenApi\OpenApiResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Throwable;

/**
 * Class RevokeCustomRolePermissionResponder
 */
final readonly class RevokeCustomRolePermissionResponder
{
    /**
     * Constructs RevokeCustomRolePermissionResponder
     */
    public function __construct(private AccountResponse $failures)
    {
    }

    /**
     * Returns the result without exposing internal errors
     */
    #[OpenApiResponse(
        'account_role_revoke',
        null,
        [...AccountWire::MUTATE, 404],
        special: [409 => AccountWire::ROLE_CONFLICT]
    )]
    public function respond(?Throwable $result): JsonResponse
    {
        return $result === null ? $this->failures->acknowledge() : $this->failures->failure($result);
    }
}
