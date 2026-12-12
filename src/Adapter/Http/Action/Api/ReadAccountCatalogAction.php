<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api;

use App\Adapter\Http\Account\AccountCatalog;
use App\Adapter\Http\Account\AccountCatalogReferences;
use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Responder\Api\AccountCatalogResponder;
use App\Adapter\Http\Responder\Api\SessionResponder;
use App\Adapter\Http\Security\Account\CookieMutationAdmission;
use App\Adapter\Http\Security\Account\ProtectedAccountAccess;
use Fight\AccessControl\Domain\AccessControl\Permission\Query\PermissionView;
use Fight\AccessControl\Domain\AccessControl\Role\Query\RoleView;
use Fight\AccessControl\Domain\AccessControl\User\Query\UserView;
use Fight\Common\Application\Messaging\Query\QueryBus;
use ProjectTooling\OpenApi\OpenApiOperation;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Throwable;

/**
 * Class ReadAccountCatalogAction
 *
 * Reads one administrative catalog record without exposing private fields.
 */
final readonly class ReadAccountCatalogAction
{
    /**
     * Constructs ReadAccountCatalogAction
     */
    public function __construct(
        private CookieMutationAdmission $transport,
        private ProtectedAccountAccess $access,
        private QueryBus $queries,
        private AccountCatalogReferences $references,
        private AccountCatalogResponder $responder,
        private SessionResponder $failures
    ) {
    }

    /**
     * Checks current authority before looking up the requested identity
     */
    #[OpenApiOperation(
        'account_read_users',
        'Read one User (READ_USERS).',
        AccountCatalogResponder::class,
        AccountWire::BEARER
    )]
    #[OpenApiOperation(
        'account_read_roles',
        'Read one Role (READ_ROLES).',
        AccountCatalogResponder::class,
        AccountWire::BEARER
    )]
    #[OpenApiOperation(
        'account_read_permissions',
        'Read one Permission (READ_PERMISSIONS).',
        AccountCatalogResponder::class,
        AccountWire::BEARER
    )]
    #[IsGranted(
        new Expression('is_granted("PERMISSION_TO:" ~ subject)'),
        subject: new Expression('request.attributes.get("_account_permission", "")')
    )]
    #[Route(
        '/api/v1/users/{recordId}',
        name: 'account_read_users',
        defaults: [
            'catalog'             => 'users',
            '_account_permission' => AccountCatalog::READ_PERMISSIONS['users']
        ],
        methods: ['GET']
    )]
    #[Route(
        '/api/v1/roles/{recordId}',
        name: 'account_read_roles',
        defaults: [
            'catalog'             => 'roles',
            '_account_permission' => AccountCatalog::READ_PERMISSIONS['roles']
        ],
        methods: ['GET']
    )]
    #[Route(
        '/api/v1/permissions/{recordId}',
        name: 'account_read_permissions',
        defaults: [
            'catalog'             => 'permissions',
            '_account_permission' => AccountCatalog::READ_PERMISSIONS['permissions']
        ],
        methods: ['GET']
    )]
    public function handle(Request $request, string $catalog, string $recordId): JsonResponse
    {
        try {
            $selection = AccountCatalog::from($catalog);
            $this->transport->assertRead($request);
            $this->access->requirePermission($selection->permission());
            /** @var UserView|RoleView|PermissionView $record */
            $record = $this->queries->fetch($selection->detail($recordId));

            return $this->responder->respond($record, $this->references->userRoles([$record]));
        } catch (Throwable $throwable) {
            return $this->failures->respond($throwable);
        }
    }
}
