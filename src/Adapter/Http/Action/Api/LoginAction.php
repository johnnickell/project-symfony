<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api;

use App\Adapter\Http\Input\Account\AccountAuthInput;
use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Responder\Api\SessionResponder;
use Fight\AccessControl\Application\AccessControl\User\Authentication\UserAuthentication;
use ProjectTooling\OpenApi\OpenApiOperation;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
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
    #[OpenApiOperation(
        'account_login',
        'Sign in with a canonical email and password.',
        SessionResponder::class,
        AccountWire::NONCE,
        body: [
            'email'    => AccountWire::EMAIL,
            'password' => AccountWire::CURRENT_PASSWORD,
            'remember' => ['type' => 'boolean']
        ]
    )]
    #[Route(
        '/api/v1/auth/login',
        name: 'account_login',
        defaults: ['_account_no_bearer_method' => 'POST'],
        methods: ['POST']
    )]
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
