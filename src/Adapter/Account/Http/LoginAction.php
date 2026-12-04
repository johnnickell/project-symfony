<?php

declare(strict_types=1);

namespace App\Adapter\Account\Http;

use Fight\AccessControl\Application\AccessControl\User\Authentication\UserAuthentication;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Throwable;

/**
 * Class LoginAction
 *
 * Establishes one browser session through package authentication
 */
final readonly class LoginAction
{
    /**
     * Constructs LoginAction
     */
    public function __construct(
        private AccountAuthInput $input,
        private UserAuthentication $authentication,
        private SessionResponder $responder
    ) {
    }

    /**
     * Returns access authority and rotates the browser nonce only on success
     */
    public function handle(Request $request): JsonResponse
    {
        try {
            $input = $this->input->login($request);
            $tokens = $this->authentication->login($input['email'], $input['password'], $input['remember']);

            return $this->responder->respond($tokens, rotate: true);
        } catch (Throwable $throwable) {
            return $this->responder->respond($throwable);
        }
    }
}
