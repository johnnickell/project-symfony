<?php

declare(strict_types=1);

namespace App\Adapter\Http\Responder\Api\V1\Users;

use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Response\AccountCatalogResponse;
use App\Adapter\Http\Response\AccountResponse;
use Fight\AccessControl\Domain\AccessControl\Role\Query\RoleView;
use Fight\AccessControl\Domain\AccessControl\User\Query\UserView;
use Fight\Common\Domain\Repository\ResultSet;
use ProjectTooling\OpenApi\OpenApiResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Throwable;

/**
 * Class ListUsersResponder
 */
final readonly class ListUsersResponder
{
    /**
     * Constructs ListUsersResponder
     */
    public function __construct(private AccountCatalogResponse $catalog, private AccountResponse $failures)
    {
    }

    /**
     * Returns the safe User page or failure
     *
     * @param ResultSet<UserView>|Throwable $result
     * @param array<string, RoleView> $roles
     */
    #[OpenApiResponse('account_list_users', 'UserPage', AccountWire::PROTECTED)]
    public function respond(ResultSet|Throwable $result, array $roles = []): JsonResponse
    {
        if ($result instanceof Throwable) {
            return $this->failures->failure($result);
        }

        return $this->catalog->respond($result, $roles);
    }
}
