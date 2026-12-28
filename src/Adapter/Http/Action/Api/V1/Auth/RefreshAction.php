<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api\V1\Auth;

use App\Adapter\Http\Input\Account\AccountAuthOperation;
use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Responder\Api\V1\Auth\RefreshResponder;
use App\Adapter\Security\Access\AccountAuthAttempts;
use App\Adapter\Security\Access\AccountCookies;
use Fight\AccessControl\Application\AccessControl\RefreshSession\SessionLifecycle;
use Fight\AccessControl\Domain\AccessControl\Audit\AnonymousId;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Exception\RefreshSessionNotFoundException;
use Fight\Common\Application\Attribute\JsonBody;
use Fight\Common\Application\Attribute\Validation;
use Fight\Common\Application\Error\Exception\AuthenticationRequired;
use Fight\Common\Application\Error\Exception\StateConflict;
use Fight\Common\Application\HttpFoundation\HttpMethod;
use ProjectTooling\OpenApi\OpenApiOperation;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Throwable;

/**
 * Class RefreshAction
 *
 * Makes one admitted refresh attempt without retrying or masking a conflict
 */
final readonly class RefreshAction
{
    /**
     * Constructs RefreshAction
     */
    public function __construct(
        private AccountAuthAttempts $attempts,
        private AccountCookies $cookies,
        private SessionLifecycle $sessions,
        private RefreshResponder $responder
    ) {
    }

    /**
     * Replaces refresh material only for a winning rotation
     */
    #[OpenApiOperation(
        'account_refresh',
        'Rotate the current browser session once; do not retry conflicts.',
        RefreshResponder::class,
        AccountWire::REFRESH,
        body: []
    )]
    #[JsonBody]
    #[Validation]
    #[Route(
        '/api/v1/auth/refresh',
        name: 'account_refresh',
        defaults: ['_account_no_bearer_method' => HttpMethod::POST],
        methods: [HttpMethod::POST]
    )]
    public function handle(Request $request): JsonResponse
    {
        try {
            $peer = (string) $request->server->get('REMOTE_ADDR');
            $this->attempts->checkEndpoint(AccountAuthOperation::REFRESH, $peer);
        } catch (Throwable $throwable) {
            return $this->responder->respond($throwable);
        }

        try {
            $credential = $this->cookies->credential($request);
            if ($credential === null) {
                throw new AuthenticationRequired();
            }

            $tokens = $this->sessions->refresh($credential, AnonymousId::generate())->getTokenSet();

            return $this->responder->respond($tokens ?? new StateConflict());
        } catch (RefreshSessionNotFoundException) {
            return $this->responder->respond(new AuthenticationRequired(), clear: true);
        } catch (Throwable $failure) {
            return $this->responder->respond($failure, clear: true);
        }
    }
}
