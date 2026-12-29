<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api\V1\Permissions;

use App\Adapter\Http\Input\RouteId;
use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Responder\Api\V1\Permissions\ReadPermissionResponder;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionId;
use Fight\AccessControl\Domain\AccessControl\Permission\Query\GetPermissionById;
use Fight\AccessControl\Domain\AccessControl\Permission\Query\PermissionView;
use Fight\Common\Application\HttpFoundation\HttpMethod;
use Fight\Common\Application\Messaging\Query\QueryBus;
use ProjectTooling\OpenApi\OpenApiOperation;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Throwable;

/**
 * Class ReadPermissionAction
 */
final readonly class ReadPermissionAction
{
    /**
     * Constructs ReadPermissionAction
     */
    public function __construct(
        private QueryBus $queryBus,
        private ReadPermissionResponder $responder
    ) {
    }

    /**
     * Reads the authorized Permission detail
     */
    #[OpenApiOperation(
        'account_read_permissions',
        'Read one Permission (%permissions%).',
        ReadPermissionResponder::class,
        AccountWire::BEARER
    )]
    #[IsGranted('PERMISSION_TO:READ_PERMISSIONS')]
    #[Route(
        '/api/v1/permissions/{recordId}',
        name: 'account_read_permissions',
        methods: [HttpMethod::GET]
    )]
    public function handle(string $recordId): JsonResponse
    {
        try {
            $id = PermissionId::fromString(RouteId::canonical($recordId));
            /** @var PermissionView $result */
            $result = $this->queryBus->fetch(new GetPermissionById($id));

            return $this->responder->respond($result);
        } catch (Throwable $throwable) {
            return $this->responder->respond($throwable);
        }
    }
}
