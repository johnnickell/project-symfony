<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api\V1\Roles;

use App\Adapter\Http\Input\Account\CatalogPageInput;
use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Responder\Api\V1\Roles\ListRolesResponder;
use Fight\AccessControl\Domain\AccessControl\Role\Query\ListRoles;
use Fight\AccessControl\Domain\AccessControl\Role\Query\RoleView;
use Fight\Common\Application\HttpFoundation\HttpMethod;
use Fight\Common\Application\Messaging\Query\QueryBus;
use Fight\Common\Domain\Repository\ResultSet;
use ProjectTooling\OpenApi\OpenApiOperation;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Throwable;

/**
 * Class ListRolesAction
 */
final readonly class ListRolesAction
{
    /**
     * Constructs ListRolesAction
     */
    public function __construct(
        private QueryBus $queryBus,
        private ListRolesResponder $responder
    ) {
    }

    /**
     * Reads the authorized Role page
     */
    #[OpenApiOperation(
        'account_list_roles',
        'List roles (%permissions%) with stable ID ties; no search.',
        ListRolesResponder::class,
        AccountWire::BEARER,
        parameters: [
            ...AccountWire::PAGE,
            [
                'name'   => 'sort',
                'in'     => 'query',
                'schema' => ['type' => 'string', 'enum' => ['ID', 'Created', 'Name'], 'default' => 'Created']
            ],
            AccountWire::ORDER
        ]
    )]
    #[IsGranted('PERMISSION_TO:READ_ROLES')]
    #[Route(
        '/api/v1/roles',
        name: 'account_list_roles',
        defaults: ['_account_read_with_query' => true],
        methods: [HttpMethod::GET]
    )]
    public function handle(Request $request): JsonResponse
    {
        try {
            $pagination = CatalogPageInput::parse($request->getRequestUri(), sortByName: true);
            /** @var ResultSet<RoleView> $result */
            $result = $this->queryBus->fetch(new ListRoles($pagination));

            return $this->responder->respond($result);
        } catch (Throwable $throwable) {
            return $this->responder->respond($throwable);
        }
    }
}
