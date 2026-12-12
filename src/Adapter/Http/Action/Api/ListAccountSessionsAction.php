<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api;

use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Responder\Api\AccountSessionListResponder;
use App\Adapter\Http\Responder\Api\SessionResponder;
use App\Adapter\Http\Security\Account\CookieMutationAdmission;
use App\Adapter\Http\Security\Account\ProtectedAccountAccess;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Exception\SessionAdministrationAuthorizationException;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Query\ListActiveSessions;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Query\SessionView;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Application\Error\Exception\InvalidInput;
use Fight\Common\Application\Error\Exception\PermissionDenied;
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
 * Class ListAccountSessionsAction
 *
 * Lists active sessions under distinct self-service and administrative authority
 */
final readonly class ListAccountSessionsAction
{
    /**
     * Constructs ListAccountSessionsAction
     */
    public function __construct(
        private CookieMutationAdmission $transport,
        private ProtectedAccountAccess $access,
        private QueryBus $queries,
        private AccountSessionListResponder $responder,
        private SessionResponder $failures
    ) {
    }

    /**
     * Fetches a bounded page for the current owner or an admitted administrative target
     */
    #[OpenApiOperation(
        'account_own_sessions',
        'List own sessions (READ_OWN_SESSIONS).',
        AccountSessionListResponder::class,
        AccountWire::BEARER,
        parameters: AccountWire::PAGE
    )]
    #[OpenApiOperation(
        'account_other_sessions',
        'List sessions for an eligible other user (READ_SESSIONS).',
        AccountSessionListResponder::class,
        AccountWire::BEARER,
        parameters: AccountWire::PAGE
    )]
    #[IsGranted(
        new Expression(
            'is_granted(subject === null ? "PERMISSION_TO:READ_OWN_SESSIONS" : "PERMISSION_TO:READ_SESSIONS")'
        ),
        subject: 'userId'
    )]
    #[Route(
        '/api/v1/me/sessions',
        name: 'account_own_sessions',
        defaults: ['_account_read_with_query' => true],
        methods: ['GET']
    )]
    #[Route(
        '/api/v1/users/{userId}/sessions',
        name: 'account_other_sessions',
        defaults: ['_account_read_with_query' => true],
        methods: ['GET']
    )]
    public function handle(Request $request, ?string $userId): JsonResponse
    {
        try {
            $this->transport->assertRead($request, allowQuery: true);
            $principal = $this->access->requirePermission($userId === null ? 'READ_OWN_SESSIONS' : 'READ_SESSIONS');
            $actor = $principal->getUserId();
            $target = $actor;
            if ($userId !== null) {
                $target = UserId::fromString(ProtectedAccountAccess::canonicalId($userId));
                if ($actor->equals($target)) {
                    throw new PermissionDenied();
                }
            }

            /** @var ResultSet<SessionView> $sessions */
            $sessions = $this->queries->fetch(new ListActiveSessions(
                $actor,
                $target,
                $principal->getRefreshSessionId(),
                $this->pagination($request)
            ));

            return $this->responder->respond($sessions);
        } catch (SessionAdministrationAuthorizationException) {
            return $this->failures->respond(new PermissionDenied());
        } catch (Throwable $failure) {
            return $this->failures->respond($failure);
        }
    }

    /**
     * Validates at most one value for each supported bounded page parameter
     */
    private function pagination(Request $request): Pagination
    {
        $raw = explode('?', $request->getRequestUri(), 2)[1] ?? '';
        $parsed = [];
        if ($raw !== '') {
            if (strlen($raw) > 64) {
                throw new InvalidInput();
            }

            foreach (explode('&', $raw) as $pair) {
                if (
                    preg_match('/\A(page|per_page)=([0-9]{1,4})\z/', $pair, $parts) !== 1 || isset($parsed[$parts[1]])
                ) {
                    throw new InvalidInput();
                }

                $value = (int) $parts[2];
                if ($value < 1 || $value > ($parts[1] === 'page' ? 1000 : 100)) {
                    throw new InvalidInput();
                }

                $parsed[$parts[1]] = $value;
            }
        }

        return Pagination::strict($parsed['page'] ?? 1, $parsed['per_page'] ?? 25);
    }
}
