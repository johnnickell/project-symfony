<?php

declare(strict_types=1);

namespace App\Adapter\Http\Responder\Api\V1\Roles;

use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Response\AccountCatalogResponse;
use App\Adapter\Http\Response\AccountResponse;
use Fight\AccessControl\Domain\AccessControl\Role\Query\RoleView;
use Fight\Common\Domain\Repository\ResultSet;
use ProjectTooling\OpenApi\OpenApiResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Throwable;

/**
 * Class ListRolesResponder
 */
final readonly class ListRolesResponder
{
    /**
     * Constructs ListRolesResponder
     */
    public function __construct(private AccountCatalogResponse $catalog, private AccountResponse $failures)
    {
    }

    /**
     * Returns the safe Role page or failure
     *
     * @param ResultSet<RoleView>|Throwable $result
     */
    #[OpenApiResponse('account_list_roles', 'RolePage', AccountWire::PROTECTED)]
    public function respond(ResultSet|Throwable $result): JsonResponse
    {
        return $result instanceof Throwable ? $this->failures->failure($result) : $this->catalog->respond($result);
    }
}
