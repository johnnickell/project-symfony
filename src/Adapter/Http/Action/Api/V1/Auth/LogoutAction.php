<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api\V1\Auth;

use App\Adapter\Http\Input\Account\AccountAuthOperation;
use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Responder\Api\V1\Auth\LogoutResponder;
use App\Adapter\Security\Access\AccountAuthAttempts;
use App\Adapter\Security\Access\AccountCookies;
use Fight\AccessControl\Application\AccessControl\RefreshSession\SessionLifecycle;
use Fight\AccessControl\Domain\AccessControl\Audit\AnonymousId;
use Fight\Common\Application\Attribute\JsonBody;
use Fight\Common\Application\Attribute\Validation;
use Fight\Common\Application\Error\Exception\AuthenticationRequired;
use Fight\Common\Application\HttpFoundation\HttpMethod;
use ProjectTooling\OpenApi\OpenApiOperation;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Throwable;

/**
 * Class LogoutAction
 *
 * Ends the current browser session without disclosing whether it existed
 */
final readonly class LogoutAction
{
    /**
     * Constructs LogoutAction
     */
    public function __construct(
        private AccountAuthAttempts $attempts,
        private AccountCookies $cookies,
        private SessionLifecycle $sessions,
        private LogoutResponder $responder
    ) {
    }

    /**
     * Clears both cookies after admitted logout even when revocation is unconfirmed
     */
    #[OpenApiOperation(
        'account_logout',
        'Clear cookies and sign out the session if a refresh cookie is present.',
        LogoutResponder::class,
        AccountWire::NONCE,
        body: []
    )]
    #[JsonBody]
    #[Validation]
    #[Route(
        '/api/v1/auth/logout',
        name: 'account_logout',
        defaults: ['_account_no_bearer_method' => HttpMethod::POST],
        methods: [HttpMethod::POST]
    )]
    public function handle(Request $request): JsonResponse
    {
        try {
            $this->attempts->checkEndpoint(AccountAuthOperation::LOGOUT, (string) $request->server->get('REMOTE_ADDR'));
        } catch (Throwable $throwable) {
            return $this->responder->respond($throwable);
        }

        try {
            $credential = $this->cookies->credential($request);
            if ($credential !== null) {
                $this->sessions->logout($credential, AnonymousId::generate());
            }
        } catch (AuthenticationRequired) {
            // An absent or terminal session is indistinguishable from admitted logout.
        } catch (Throwable $failure) {
            return $this->responder->respond($failure, clear: true);
        }

        return $this->responder->respond(null, clear: true);
    }
}
