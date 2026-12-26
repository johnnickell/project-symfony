<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api\V1\Users;

use App\Adapter\Http\Account\AccountCatalogQueries;
use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Responder\Api\V1\Users\ReadUserResponder;
use App\Adapter\Http\Security\Account\CookieMutationAdmission;
use App\Adapter\Http\Security\Account\ProtectedAccountAccess;
use Fight\AccessControl\Domain\AccessControl\User\Query\GetUserById;
use Fight\AccessControl\Domain\AccessControl\User\Query\UserView;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Application\Messaging\Query\QueryBus;
use ProjectTooling\OpenApi\OpenApiOperation;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Throwable;

/**
 * Class ReadUserAction
 */
final readonly class ReadUserAction
{
    private const string PERMISSION = 'READ_USERS';

    /**
     * Constructs ReadUserAction
     */
    public function __construct(
        private CookieMutationAdmission $transport,
        private ProtectedAccountAccess $access,
        private QueryBus $queries,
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
    #[IsGranted('PERMISSION_TO:'.self::PERMISSION)]
    #[Route(
        '/api/v1/users/{recordId}',
        name: 'account_read_users',
        methods: ['GET']
    )]
    public function handle(Request $request, string $recordId): JsonResponse
    {
        try {
            $this->transport->assertRead($request);
            $this->access->requirePermission(self::PERMISSION);
            $id = UserId::fromString(ProtectedAccountAccess::canonicalId($recordId));
            /** @var UserView $result */
            $result = $this->queries->fetch(new GetUserById($id));

            return $this->responder->respond($result, $this->accountCatalogQueries->userRoles([$result]));
        } catch (Throwable $throwable) {
            return $this->responder->respond($throwable);
        }
    }
}
