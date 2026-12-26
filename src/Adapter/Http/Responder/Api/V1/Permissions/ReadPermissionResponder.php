<?php

declare(strict_types=1);

namespace App\Adapter\Http\Responder\Api\V1\Permissions;

use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Response\AccountCatalogResponse;
use App\Adapter\Http\Response\AccountResponse;
use Fight\AccessControl\Domain\AccessControl\Permission\Query\PermissionView;
use ProjectTooling\OpenApi\OpenApiResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Throwable;

/**
 * Class ReadPermissionResponder
 */
final readonly class ReadPermissionResponder
{
    /**
     * Constructs ReadPermissionResponder
     */
    public function __construct(private AccountCatalogResponse $catalog, private AccountResponse $failures)
    {
    }

    /**
     * Returns the safe Permission detail or failure
     */
    #[OpenApiResponse('account_read_permissions', 'Permission', AccountWire::TARGET)]
    public function respond(PermissionView|Throwable $result): JsonResponse
    {
        return $result instanceof Throwable ? $this->failures->failure($result) : $this->catalog->respond($result);
    }
}
