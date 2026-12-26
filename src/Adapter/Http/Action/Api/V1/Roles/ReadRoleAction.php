<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api\V1\Roles;

use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Responder\Api\V1\Roles\ReadRoleResponder;
use App\Adapter\Http\Security\Account\CookieMutationAdmission;
use App\Adapter\Http\Security\Account\ProtectedAccountAccess;
use Fight\AccessControl\Domain\AccessControl\Role\Query\GetRoleById;
use Fight\AccessControl\Domain\AccessControl\Role\Query\RoleView;
use Fight\AccessControl\Domain\AccessControl\Role\RoleId;
use Fight\Common\Application\Messaging\Query\QueryBus;
use ProjectTooling\OpenApi\OpenApiOperation;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Throwable;

/**
 * Class ReadRoleAction
 */
final readonly class ReadRoleAction
{
    private const string PERMISSION = 'READ_ROLES';

    /**
     * Constructs ReadRoleAction
     */
    public function __construct(
        private CookieMutationAdmission $transport,
        private ProtectedAccountAccess $access,
        private QueryBus $queries,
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
    #[IsGranted('PERMISSION_TO:'.self::PERMISSION)]
    #[Route(
        '/api/v1/roles/{recordId}',
        name: 'account_read_roles',
        methods: ['GET']
    )]
    public function handle(Request $request, string $recordId): JsonResponse
    {
        try {
            $this->transport->assertRead($request);
            $this->access->requirePermission(self::PERMISSION);
            $id = RoleId::fromString(ProtectedAccountAccess::canonicalId($recordId));
            /** @var RoleView $result */
            $result = $this->queries->fetch(new GetRoleById($id));

            return $this->responder->respond($result);
        } catch (Throwable $throwable) {
            return $this->responder->respond($throwable);
        }
    }
}
