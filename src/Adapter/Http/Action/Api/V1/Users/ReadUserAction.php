<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api\V1\Users;

use App\Adapter\Http\Account\AccountCatalogQueries;
use App\Adapter\Http\Input\RouteId;
use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Responder\Api\V1\Users\ReadUserResponder;
use Fight\AccessControl\Domain\AccessControl\User\Query\GetUserById;
use Fight\AccessControl\Domain\AccessControl\User\Query\UserView;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Application\HttpFoundation\HttpMethod;
use Fight\Common\Application\Messaging\Query\QueryBus;
use ProjectTooling\OpenApi\OpenApiOperation;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Throwable;

/**
 * Class ReadUserAction
 */
final readonly class ReadUserAction
{
    /**
     * Constructs ReadUserAction
     */
    public function __construct(
        private QueryBus $queryBus,
        private AccountCatalogQueries $accountCatalogQueries,
        private ReadUserResponder $responder
    ) {
    }

    /**
     * Reads the authorized User detail
     */
    #[OpenApiOperation(
        'account_read_users',
        'Read one User (%permissions%).',
        ReadUserResponder::class,
        AccountWire::BEARER
    )]
    #[IsGranted('PERMISSION_TO:READ_USERS')]
    #[Route(
        '/api/v1/users/{recordId}',
        name: 'account_read_users',
        methods: [HttpMethod::GET]
    )]
    public function handle(string $recordId): JsonResponse
    {
        try {
            $id = UserId::fromString(RouteId::canonical($recordId));
            /** @var UserView $result */
            $result = $this->queryBus->fetch(new GetUserById($id));

            return $this->responder->respond($result, $this->accountCatalogQueries->userRoles([$result]));
        } catch (Throwable $throwable) {
            return $this->responder->respond($throwable);
        }
    }
}
