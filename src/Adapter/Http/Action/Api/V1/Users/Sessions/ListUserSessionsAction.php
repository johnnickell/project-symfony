<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api\V1\Users\Sessions;

use App\Adapter\Http\Account\SessionAdministration;
use App\Adapter\Http\Input\Account\SessionPageInput;
use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Responder\Api\V1\Sessions\ListSessionsResponder;
use App\Adapter\Http\Security\Account\CookieMutationAdmission;
use App\Adapter\Http\Security\Account\ProtectedAccountAccess;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Exception\SessionAdministrationAuthorizationException;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Query\ListActiveSessions;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Query\SessionView;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Application\Error\Exception\PermissionDenied;
use Fight\Common\Application\Messaging\Query\QueryBus;
use Fight\Common\Domain\Repository\ResultSet;
use ProjectTooling\OpenApi\OpenApiOperation;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Throwable;

/**
 * Class ListUserSessionsAction
 *
 * Lists active sessions under distinct self-service and administrative authority
 */
final readonly class ListUserSessionsAction
{
    private const string PERMISSION = 'READ_SESSIONS';

    /**
     * Constructs ListUserSessionsAction
     */
    public function __construct(
        private CookieMutationAdmission $transport,
        private ProtectedAccountAccess $access,
        private SessionAdministration $administration,
        private QueryBus $queries,
        private ListSessionsResponder $responder
    ) {
    }

    /**
     * Fetches a bounded page for the current owner or an admitted administrative target
     */
    #[OpenApiOperation(
        'account_other_sessions',
        'List sessions for an eligible other user (%permissions%).',
        ListSessionsResponder::class,
        AccountWire::BEARER,
        parameters: AccountWire::PAGE
    )]
    #[IsGranted('PERMISSION_TO:'.self::PERMISSION)]
    #[Route(
        '/api/v1/users/{userId}/sessions',
        name: 'account_other_sessions',
        defaults: ['_account_read_with_query' => true],
        methods: ['GET']
    )]
    public function handle(Request $request, string $userId): JsonResponse
    {
        try {
            $this->transport->assertRead($request, allowQuery: true);
            $principal = $this->access->requirePermission(self::PERMISSION);
            $actor = $principal->getUserId();
            $target = UserId::fromString(ProtectedAccountAccess::canonicalId($userId));
            if ($actor->equals($target)) {
                throw new PermissionDenied();
            }

            $page = SessionPageInput::parse($request);
            $this->administration->admit($principal, $target, self::PERMISSION);

            /** @var ResultSet<SessionView> $sessions */
            $sessions = $this->queries->fetch(new ListActiveSessions(
                $actor,
                $target,
                $principal->getRefreshSessionId(),
                $page
            ));

            return $this->responder->respond($sessions);
        } catch (SessionAdministrationAuthorizationException) {
            return $this->responder->respond(new PermissionDenied());
        } catch (Throwable $failure) {
            return $this->responder->respond($failure);
        }
    }
}
