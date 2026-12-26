<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api\V1\Me\Sessions;

use App\Adapter\Http\Input\Account\SessionPageInput;
use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Responder\Api\V1\Sessions\ListSessionsResponder;
use App\Adapter\Http\Security\Account\CookieMutationAdmission;
use App\Adapter\Http\Security\Account\ProtectedAccountAccess;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Exception\SessionAdministrationAuthorizationException;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Query\ListActiveSessions;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Query\SessionView;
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
 * Class ListOwnSessionsAction
 *
 * Lists active sessions under distinct self-service and administrative authority
 */
final readonly class ListOwnSessionsAction
{
    private const string PERMISSION = 'READ_OWN_SESSIONS';

    /**
     * Constructs ListOwnSessionsAction
     */
    public function __construct(
        private CookieMutationAdmission $transport,
        private ProtectedAccountAccess $access,
        private QueryBus $queries,
        private ListSessionsResponder $responder
    ) {
    }

    /**
     * Fetches a bounded page for the current owner or an admitted administrative target
     */
    #[OpenApiOperation(
        'account_own_sessions',
        'List own sessions (%permissions%).',
        ListSessionsResponder::class,
        AccountWire::BEARER,
        parameters: AccountWire::PAGE
    )]
    #[IsGranted('PERMISSION_TO:'.self::PERMISSION)]
    #[Route(
        '/api/v1/me/sessions',
        name: 'account_own_sessions',
        defaults: ['_account_read_with_query' => true],
        methods: ['GET']
    )]
    public function handle(Request $request): JsonResponse
    {
        try {
            $this->transport->assertRead($request, allowQuery: true);
            $principal = $this->access->requirePermission(self::PERMISSION);
            $actor = $principal->getUserId();
            $target = $actor;

            /** @var ResultSet<SessionView> $sessions */
            $sessions = $this->queries->fetch(new ListActiveSessions(
                $actor,
                $target,
                $principal->getRefreshSessionId(),
                SessionPageInput::parse($request)
            ));

            return $this->responder->respond($sessions);
        } catch (SessionAdministrationAuthorizationException) {
            return $this->responder->respond(new PermissionDenied());
        } catch (Throwable $failure) {
            return $this->responder->respond($failure);
        }
    }
}
