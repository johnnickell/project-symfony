<?php

declare(strict_types=1);

namespace App\Adapter\Http\Responder\Api\V1\Permissions;

use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Response\AccountCatalogResponse;
use App\Adapter\Http\Response\AccountResponse;
use Fight\AccessControl\Domain\AccessControl\Permission\Query\PermissionView;
use Fight\Common\Domain\Repository\ResultSet;
use ProjectTooling\OpenApi\OpenApiResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Throwable;

/**
 * Class ListPermissionsResponder
 */
final readonly class ListPermissionsResponder
{
    /**
     * Constructs ListPermissionsResponder
     */
    public function __construct(private AccountCatalogResponse $catalog, private AccountResponse $failures)
    {
    }

    /**
     * Returns the safe Permission page or failure
     *
     * @param ResultSet<PermissionView>|Throwable $result
     */
    #[OpenApiResponse('account_list_permissions', 'PermissionPage', AccountWire::PROTECTED)]
    public function respond(ResultSet|Throwable $result): JsonResponse
    {
        return $result instanceof Throwable ? $this->failures->failure($result) : $this->catalog->respond($result);
    }
}
