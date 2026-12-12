<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api\Session;

use App\Adapter\Http\Account\AccountAdministrationCommit;
use App\Adapter\Http\Account\CurrentSessionConflict;
use App\Adapter\Http\Input\Account\AccountAuthInput;
use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Responder\Api\Session\RevokeOwnSessionResponder;
use App\Adapter\Http\Security\Account\ProtectedAccountAccess;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Command\RevokeSession;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionId;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionRepository;
use Fight\Common\Application\Error\Exception\InvalidInput;
use Fight\Common\Application\Error\Exception\PermissionDenied;
use Fight\Common\Application\Error\Exception\ResourceNotFound;
use Fight\Common\Application\Error\Exception\StateConflict;
use ProjectTooling\OpenApi\OpenApiOperation;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Throwable;

/**
 * Class RevokeOwnSessionAction
 *
 * Admits one explicit session without taking audit or revocation ownership from the package
 */
final readonly class RevokeOwnSessionAction
{
    private const string PERMISSION = 'DELETE_OWN_SESSIONS';

    /**
     * Constructs RevokeOwnSessionAction
     */
    public function __construct(
        private AccountAuthInput $input,
        private ProtectedAccountAccess $access,
        private RefreshSessionRepository $sessions,
        private AccountAdministrationCommit $commit,
        private RevokeOwnSessionResponder $responder
    ) {
    }

    /**
     * Dispatches revocation only for the admitted owner and leaves the current session alone
     */
    #[OpenApiOperation(
        'account_revoke_own_session',
        'Revoke another own session (%permissions%); use Logout for the current session.',
        RevokeOwnSessionResponder::class,
        AccountWire::BEARER,
        body: []
    )]
    #[IsGranted('PERMISSION_TO:'.self::PERMISSION)]
    #[Route('/api/v1/me/sessions/{sessionId}', name: 'account_revoke_own_session', methods: ['DELETE'])]
    public function handle(
        #[SensitiveParameter] Request $request,
        string $sessionId
    ): JsonResponse {
        try {
            $principal = $this->access->requirePermission(self::PERMISSION);
            $actor = $principal->getUserId();
            $current = $principal->getRefreshSessionId();
            $id = RefreshSessionId::fromString(ProtectedAccountAccess::canonicalId($sessionId));
            $input = get_object_vars($this->input->protectedMutation($request, 'DELETE'));
            $reason = null;
            $owner = $actor;
            if ($input !== []) {
                throw new InvalidInput();
            }

            if ($current->equals($id)) {
                return $this->responder->respond(new CurrentSessionConflict());
            }

            $session = $this->sessions->getById($id);
            if ($session === null || !$session->getId()->equals($id) || !$session->getUserId()->equals($owner)) {
                throw new StateConflict();
            }

            try {
                $this->commit->execute($principal, self::PERMISSION, new RevokeSession($actor, $current, $id, $reason));
            } catch (ResourceNotFound | PermissionDenied) {
                throw new StateConflict();
            }

            return $this->responder->respond(null);
        } catch (Throwable $throwable) {
            return $this->responder->respond($throwable);
        }
    }
}
