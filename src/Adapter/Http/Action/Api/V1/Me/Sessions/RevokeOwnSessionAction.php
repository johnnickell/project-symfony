<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api\V1\Me\Sessions;

use App\Adapter\Http\Account\CurrentSessionConflict;
use App\Adapter\Http\Input\RouteId;
use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Responder\Api\V1\Sessions\RevokeSessionResponder;
use App\Adapter\Security\Access\AccountIdentity;
use App\Adapter\Security\Access\CookieMutationAdmission;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Command\RevokeSession;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionId;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionRepository;
use Fight\Common\Application\Error\Exception\InvalidInput;
use Fight\Common\Application\Error\Exception\PermissionDenied;
use Fight\Common\Application\Error\Exception\ResourceNotFound;
use Fight\Common\Application\Error\Exception\StateConflict;
use Fight\Common\Application\HttpFoundation\HttpMethod;
use Fight\Common\Application\Messaging\Command\CommandBus;
use Fight\Common\Application\Validation\Data\JsonObjectDecoder;
use ProjectTooling\OpenApi\OpenApiOperation;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Throwable;

/**
 * Class RevokeOwnSessionAction
 *
 * Admits one explicit session without taking audit or revocation ownership from the package
 */
final readonly class RevokeOwnSessionAction
{
    /**
     * Constructs RevokeOwnSessionAction
     */
    public function __construct(
        private CookieMutationAdmission $transport,
        private RefreshSessionRepository $sessions,
        private CommandBus $commandBus,
        private RevokeSessionResponder $responder
    ) {
    }

    /**
     * Dispatches revocation only for the admitted owner and leaves the current session alone
     */
    #[OpenApiOperation(
        'account_revoke_own_session',
        'Revoke another own session (%permissions%); use Logout for the current session.',
        RevokeSessionResponder::class,
        AccountWire::BEARER,
        body: []
    )]
    #[IsGranted('PERMISSION_TO:DELETE_OWN_SESSIONS')]
    #[Route('/api/v1/me/sessions/{sessionId}', name: 'account_revoke_own_session', methods: [HttpMethod::DELETE])]
    public function handle(
        #[SensitiveParameter] Request $request,
        string $sessionId,
        #[CurrentUser] AccountIdentity $identity
    ): JsonResponse {
        try {
            $principal = $identity->principal;
            $actor = $principal->getUserId();
            $current = $principal->getRefreshSessionId();
            $id = RefreshSessionId::fromString(RouteId::canonical($sessionId));
            $this->transport->assertJsonMutation($request);
            if (JsonObjectDecoder::decode($this->transport->boundedBody($request, 4096)) !== []) {
                throw new InvalidInput();
            }

            if ($current->equals($id)) {
                return $this->responder->respond(new CurrentSessionConflict());
            }

            $session = $this->sessions->getById($id);
            if ($session === null || !$session->getId()->equals($id) || !$session->getUserId()->equals($actor)) {
                throw new StateConflict();
            }

            try {
                $this->commandBus->execute(new RevokeSession($actor, $current, $id, null));
            } catch (ResourceNotFound | PermissionDenied) {
                throw new StateConflict();
            }

            return $this->responder->respond(null);
        } catch (Throwable $throwable) {
            return $this->responder->respond($throwable);
        }
    }
}
