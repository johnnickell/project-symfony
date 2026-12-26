<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api\V1\Permissions;

use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Responder\Api\V1\Permissions\ReadPermissionResponder;
use App\Adapter\Http\Security\Account\CookieMutationAdmission;
use App\Adapter\Http\Security\Account\ProtectedAccountAccess;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionId;
use Fight\AccessControl\Domain\AccessControl\Permission\Query\GetPermissionById;
use Fight\AccessControl\Domain\AccessControl\Permission\Query\PermissionView;
use Fight\Common\Application\Messaging\Query\QueryBus;
use ProjectTooling\OpenApi\OpenApiOperation;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Throwable;

/**
 * Class ReadPermissionAction
 */
final readonly class ReadPermissionAction
{
    private const string PERMISSION = 'READ_PERMISSIONS';

    /**
     * Constructs ReadPermissionAction
     */
    public function __construct(
        private CookieMutationAdmission $transport,
        private ProtectedAccountAccess $access,
        private QueryBus $queries,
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
    #[IsGranted('PERMISSION_TO:'.self::PERMISSION)]
    #[Route(
        '/api/v1/permissions/{recordId}',
        name: 'account_read_permissions',
        methods: ['GET']
    )]
    public function handle(Request $request, string $recordId): JsonResponse
    {
        try {
            $this->transport->assertRead($request);
            $this->access->requirePermission(self::PERMISSION);
            $id = PermissionId::fromString(ProtectedAccountAccess::canonicalId($recordId));
            /** @var PermissionView $result */
            $result = $this->queries->fetch(new GetPermissionById($id));

            return $this->responder->respond($result);
        } catch (Throwable $throwable) {
            return $this->responder->respond($throwable);
        }
    }
}
