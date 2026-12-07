<?php

declare(strict_types=1);

namespace App\Adapter\Account\Http;

use Fight\AccessControl\Domain\AccessControl\Permission\Query\PermissionView;
use Fight\AccessControl\Domain\AccessControl\Role\Query\RoleView;
use Fight\AccessControl\Domain\AccessControl\User\Query\UserView;
use Fight\Common\Application\Messaging\Query\QueryBus;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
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
    #[IsGranted(
        new Expression('is_granted("PERMISSION_TO:" ~ subject)'),
        subject: new Expression('request.attributes.get("_account_permission", "")')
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
