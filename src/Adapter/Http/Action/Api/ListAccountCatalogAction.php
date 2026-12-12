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
use Fight\Common\Application\Error\Exception\InvalidInput;
use Fight\Common\Application\Messaging\Query\QueryBus;
use Fight\Common\Domain\Repository\Pagination;
use Fight\Common\Domain\Repository\ResultSet;
use ProjectTooling\OpenApi\OpenApiOperation;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Throwable;

/**
 * Class ListAccountCatalogAction
 *
 * Reads a bounded page of the selected administrative catalog.
 */
final readonly class ListAccountCatalogAction
{
    /**
     * Constructs ListAccountCatalogAction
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
     * Checks transport and permission before selecting the page
     */
    #[OpenApiOperation(
        'account_list_users',
        'List users (READ_USERS) with stable ID ties; no search.',
        AccountCatalogResponder::class,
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
    #[OpenApiOperation(
        'account_list_roles',
        'List roles (READ_ROLES) with stable ID ties; no search.',
        AccountCatalogResponder::class,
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
    #[OpenApiOperation(
        'account_list_permissions',
        'List permissions (READ_PERMISSIONS) with stable ID ties; no search.',
        AccountCatalogResponder::class,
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
    #[IsGranted(
        new Expression('is_granted("PERMISSION_TO:" ~ subject)'),
        subject: new Expression('request.attributes.get("_account_permission", "")')
    )]
    #[Route(
        '/api/v1/users',
        name: 'account_list_users',
        defaults: [
            'catalog'                  => 'users',
            '_account_permission'      => AccountCatalog::READ_PERMISSIONS['users'],
            '_account_read_with_query' => true
        ],
        methods: ['GET']
    )]
    #[Route(
        '/api/v1/roles',
        name: 'account_list_roles',
        defaults: [
            'catalog'                  => 'roles',
            '_account_permission'      => AccountCatalog::READ_PERMISSIONS['roles'],
            '_account_read_with_query' => true
        ],
        methods: ['GET']
    )]
    #[Route(
        '/api/v1/permissions',
        name: 'account_list_permissions',
        defaults: [
            'catalog'                  => 'permissions',
            '_account_permission'      => AccountCatalog::READ_PERMISSIONS['permissions'],
            '_account_read_with_query' => true
        ],
        methods: ['GET']
    )]
    public function handle(Request $request, string $catalog): JsonResponse
    {
        try {
            $selection = AccountCatalog::from($catalog);
            $this->transport->assertRead($request, allowQuery: true);
            $this->access->requirePermission($selection->permission());
            $pagination = self::pagination($request->getRequestUri(), $selection);
            /** @var ResultSet<UserView|RoleView|PermissionView> $page */
            $page = $this->queries->fetch($selection->page($pagination));

            return $this->responder->respond($page, $this->references->userRoles($page));
        } catch (Throwable $throwable) {
            return $this->failures->respond($throwable);
        }
    }

    /**
     * Maps only exact, unambiguous public query parameters into bounded SQL paging
     */
    private static function pagination(string $uri, AccountCatalog $catalog): Pagination
    {
        $query = explode('?', $uri, 2)[1] ?? '';
        if (strlen($query) > 256) {
            throw new InvalidInput();
        }

        $input = [];
        foreach ($query === '' ? [] : explode('&', $query) as $part) {
            [$label, $value] = array_pad(explode('=', $part, 2), 2, '');
            $label = urldecode($label);
            if (!in_array($label, ['page', 'per_page', 'sort', 'order'], true) || isset($input[$label])) {
                throw new InvalidInput();
            }

            $input[$label] = urldecode($value);
        }

        $page = self::boundedNumber($input['page'] ?? '1', 1000);
        $size = self::boundedNumber($input['per_page'] ?? '25', 100);
        $sort = match ($input['sort'] ?? 'Created') {
            'ID'      => 'id',
            'Created' => 'created_at',
            'Name'    => $catalog === AccountCatalog::USERS ? throw new InvalidInput() : 'name',
            default   => throw new InvalidInput()
        };
        $order = $input['order'] ?? 'asc';
        if ($order !== 'asc' && $order !== 'desc') {
            throw new InvalidInput();
        }

        return Pagination::strict($page, $size, [$sort => $order]);
    }

    /**
     * Checks positive decimal bounds before constructing Pagination
     */
    private static function boundedNumber(string $value, int $max): int
    {
        if (!ctype_digit($value) || (int) $value < 1 || (int) $value > $max) {
            throw new InvalidInput();
        }

        return (int) $value;
    }
}
