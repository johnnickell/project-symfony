<?php

declare(strict_types=1);

namespace App\Adapter\Http\Responder\Api\V1\Roles;

use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Response\AccountCatalogResponse;
use App\Adapter\Http\Response\AccountResponse;
use Fight\AccessControl\Domain\AccessControl\Role\Query\RoleView;
use ProjectTooling\OpenApi\OpenApiResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Throwable;

/**
 * Class ReadRoleResponder
 */
final readonly class ReadRoleResponder
{
    /**
     * Constructs ReadRoleResponder
     */
    public function __construct(private AccountCatalogResponse $catalog, private AccountResponse $failures)
    {
    }

    /**
     * Returns the safe Role detail or failure
     */
    #[OpenApiResponse('account_read_roles', 'Role', AccountWire::TARGET)]
    public function respond(RoleView|Throwable $result): JsonResponse
    {
        return $result instanceof Throwable ? $this->failures->failure($result) : $this->catalog->respond($result);
    }
}
