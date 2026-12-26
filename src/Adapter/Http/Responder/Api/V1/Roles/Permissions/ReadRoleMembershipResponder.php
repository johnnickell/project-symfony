<?php

declare(strict_types=1);

namespace App\Adapter\Http\Responder\Api\V1\Roles\Permissions;

use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Response\AccountCatalogResponse;
use App\Adapter\Http\Response\AccountResponse;
use Fight\AccessControl\Domain\AccessControl\Permission\Query\PermissionView;
use Fight\AccessControl\Domain\AccessControl\Role\Query\RoleView;
use ProjectTooling\OpenApi\OpenApiResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Throwable;

/**
 * Class ReadRoleMembershipResponder
 */
final readonly class ReadRoleMembershipResponder
{
    /**
     * Constructs ReadRoleMembershipResponder
     */
    public function __construct(private AccountCatalogResponse $catalog, private AccountResponse $responses)
    {
    }

    /**
     * Returns the one Role's actual assigned Permissions or a sanitized failure
     *
     * @phpstan-param list<PermissionView> $permissions
     */
    #[OpenApiResponse('account_role_membership', 'Membership', AccountWire::TARGET)]
    public function respond(RoleView|Throwable $result, array $permissions = []): JsonResponse
    {
        if ($result instanceof Throwable) {
            return $this->responses->failure($result);
        }

        return $this->catalog->respond($result, membership: $permissions);
    }
}
