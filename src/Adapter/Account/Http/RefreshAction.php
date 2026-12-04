<?php

declare(strict_types=1);

namespace App\Adapter\Account\Http;

use Fight\AccessControl\Application\AccessControl\RefreshSession\SessionLifecycle;
use Fight\AccessControl\Domain\AccessControl\Audit\AnonymousId;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Exception\RefreshSessionNotFoundException;
use Fight\Common\Application\Error\Exception\AuthenticationRequired;
use Fight\Common\Application\Error\Exception\StateConflict;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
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
        private AccountAuthInput $input,
        private AccountCookies $cookies,
        private SessionLifecycle $sessions,
        private SessionResponder $responder
    ) {
    }

    /**
     * Replaces refresh material only for a winning rotation
     */
    public function handle(Request $request): JsonResponse
    {
        try {
            $this->input->emptyMutation($request, AccountAuthOperation::REFRESH);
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
