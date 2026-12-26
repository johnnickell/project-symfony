<?php

declare(strict_types=1);

namespace App\Adapter\Http\Responder\Api\V1\Roles;

use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Response\AccountCatalogResponse;
use App\Adapter\Http\Response\AccountResponse;
use Fight\AccessControl\Domain\AccessControl\Role\RoleId;
use ProjectTooling\OpenApi\OpenApiResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Throwable;

/**
 * Class CreateCustomRoleResponder
 */
final readonly class CreateCustomRoleResponder
{
    /**
     * Constructs CreateCustomRoleResponder
     */
    public function __construct(private AccountCatalogResponse $catalog, private AccountResponse $failures)
    {
    }

    /**
     * Returns the result without exposing internal errors
     */
    #[OpenApiResponse(
        'account_role_create',
        'RoleCreated',
        AccountWire::MUTATE,
        status: 201,
        special: [409 => AccountWire::ROLE_CONFLICT]
    )]
    public function respond(RoleId|Throwable $result): JsonResponse
    {
        return $result instanceof Throwable ? $this->failures->failure($result) : $this->catalog->respond($result);
    }
}
