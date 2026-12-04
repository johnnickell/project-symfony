<?php

declare(strict_types=1);

namespace App\Adapter\Account\Http;

use Fight\AccessControl\Application\AccessControl\RefreshSession\SessionLifecycle;
use Fight\AccessControl\Domain\AccessControl\Audit\AnonymousId;
use Fight\Common\Application\Error\Exception\AuthenticationRequired;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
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
        private AccountAuthInput $input,
        private AccountCookies $cookies,
        private SessionLifecycle $sessions,
        private SessionResponder $responder
    ) {
    }

    /**
     * Clears both cookies after admitted logout even when revocation is unconfirmed
     */
    public function handle(Request $request): JsonResponse
    {
        try {
            $this->input->emptyMutation($request, AccountAuthOperation::LOGOUT);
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
