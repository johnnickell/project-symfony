<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api\V1\Permissions;

use App\Adapter\Http\Input\Account\CatalogPageInput;
use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Responder\Api\V1\Permissions\ListPermissionsResponder;
use Fight\AccessControl\Domain\AccessControl\Permission\Query\ListPermissions;
use Fight\AccessControl\Domain\AccessControl\Permission\Query\PermissionView;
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
 * Class ListPermissionsAction
 */
final readonly class ListPermissionsAction
{
    /**
     * Constructs ListPermissionsAction
     */
    public function __construct(
        private QueryBus $queryBus,
        private ListPermissionsResponder $responder
    ) {
    }

    /**
     * Reads the authorized Permission page
     */
    #[OpenApiOperation(
        'account_list_permissions',
        'List permissions (%permissions%) with stable ID ties; no search.',
        ListPermissionsResponder::class,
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
    #[IsGranted('PERMISSION_TO:READ_PERMISSIONS')]
    #[Route(
        '/api/v1/permissions',
        name: 'account_list_permissions',
        defaults: ['_account_read_with_query' => true],
        methods: [HttpMethod::GET]
    )]
    public function handle(Request $request): JsonResponse
    {
        try {
            $pagination = CatalogPageInput::parse($request->getRequestUri(), sortByName: true);
            /** @var ResultSet<PermissionView> $result */
            $result = $this->queryBus->fetch(new ListPermissions($pagination));

            return $this->responder->respond($result);
        } catch (Throwable $throwable) {
            return $this->responder->respond($throwable);
        }
    }
}
