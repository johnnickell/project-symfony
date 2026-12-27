<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api\V1\Roles;

use App\Adapter\Http\Input\RouteId;
use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Responder\Api\V1\Roles\ReadRoleResponder;
use Fight\AccessControl\Domain\AccessControl\Role\Query\GetRoleById;
use Fight\AccessControl\Domain\AccessControl\Role\Query\RoleView;
use Fight\AccessControl\Domain\AccessControl\Role\RoleId;
use Fight\Common\Application\HttpFoundation\HttpMethod;
use Fight\Common\Application\Messaging\Query\QueryBus;
use ProjectTooling\OpenApi\OpenApiOperation;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Throwable;

/**
 * Class ReadRoleAction
 */
final readonly class ReadRoleAction
{
    /**
     * Constructs ReadRoleAction
     */
    public function __construct(
        private QueryBus $queryBus,
        private ReadRoleResponder $responder
    ) {
    }

    /**
     * Reads the authorized Role detail
     */
    #[OpenApiOperation(
        'account_read_roles',
        'Read one Role (%permissions%).',
        ReadRoleResponder::class,
        AccountWire::BEARER
    )]
    #[IsGranted('PERMISSION_TO:READ_ROLES')]
    #[Route(
        '/api/v1/roles/{recordId}',
        name: 'account_read_roles',
        methods: [HttpMethod::GET]
    )]
    public function handle(string $recordId): JsonResponse
    {
        try {
            $id = RoleId::fromString(RouteId::canonical($recordId));
            /** @var RoleView $result */
            $result = $this->queryBus->fetch(new GetRoleById($id));

            return $this->responder->respond($result);
        } catch (Throwable $throwable) {
            return $this->responder->respond($throwable);
        }
    }
}
