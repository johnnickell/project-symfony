<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api\V1\Users;

use App\Adapter\Http\Account\AccountCatalogQueries;
use App\Adapter\Http\Input\Account\CatalogPageInput;
use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Responder\Api\V1\Users\ListUsersResponder;
use App\Adapter\Http\Security\Account\CookieMutationAdmission;
use App\Adapter\Http\Security\Account\ProtectedAccountAccess;
use Fight\AccessControl\Domain\AccessControl\User\Query\ListUsers;
use Fight\AccessControl\Domain\AccessControl\User\Query\UserView;
use Fight\Common\Application\Messaging\Query\QueryBus;
use Fight\Common\Domain\Repository\ResultSet;
use ProjectTooling\OpenApi\OpenApiOperation;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Throwable;

/**
 * Class ListUsersAction
 */
final readonly class ListUsersAction
{
    private const string PERMISSION = 'READ_USERS';

    /**
     * Constructs ListUsersAction
     */
    public function __construct(
        private CookieMutationAdmission $transport,
        private ProtectedAccountAccess $access,
        private QueryBus $queries,
        private AccountCatalogQueries $accountCatalogQueries,
        private ListUsersResponder $responder
    ) {
    }

    /**
     * Reads the authorized User page
     */
    #[OpenApiOperation(
        'account_list_users',
        'List users (%permissions%) with stable ID ties; no search.',
        ListUsersResponder::class,
        AccountWire::BEARER,
        parameters: [
            ...AccountWire::PAGE,
            [
                'name'   => 'sort',
                'in'     => 'query',
                'schema' => ['type' => 'string', 'enum' => ['ID', 'Created'], 'default' => 'Created']
            ],
            AccountWire::ORDER
        ]
    )]
    #[IsGranted('PERMISSION_TO:'.self::PERMISSION)]
    #[Route(
        '/api/v1/users',
        name: 'account_list_users',
        defaults: ['_account_read_with_query' => true],
        methods: ['GET']
    )]
    public function handle(Request $request): JsonResponse
    {
        try {
            $this->transport->assertRead($request, allowQuery: true);
            $this->access->requirePermission(self::PERMISSION);
            $pagination = CatalogPageInput::parse($request->getRequestUri(), sortByName: false);
            /** @var ResultSet<UserView> $result */
            $result = $this->queries->fetch(new ListUsers($pagination));

            return $this->responder->respond($result, $this->accountCatalogQueries->userRoles($result));
        } catch (Throwable $throwable) {
            return $this->responder->respond($throwable);
        }
    }
}
