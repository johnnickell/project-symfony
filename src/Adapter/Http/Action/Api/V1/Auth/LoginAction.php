<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api\V1\Auth;

use App\Adapter\Http\Input\AccountForm;
use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Responder\Api\V1\Auth\LoginResponder;
use Fight\AccessControl\Application\AccessControl\User\Authentication\UserAuthentication;
use Fight\Common\Application\Attribute\JsonBody;
use Fight\Common\Application\Attribute\Validation;
use Fight\Common\Application\HttpFoundation\HttpMethod;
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
        private UserAuthentication $authentication,
        private LoginResponder $responder
    ) {
    }

    /**
     * Returns access authority and rotates the browser nonce only on success
     */
    #[OpenApiOperation(
        'account_login',
        'Sign in with a canonical email and password.',
        LoginResponder::class,
        AccountWire::NONCE,
        body: [
            'email'    => AccountWire::EMAIL,
            'password' => AccountWire::CURRENT_PASSWORD,
            'remember' => ['type' => 'boolean']
        ]
    )]
    #[JsonBody]
    #[Validation(formName: AccountForm::RULES['names']['login'], rules: [
        [
            'field'  => 'email',
            'label'  => 'email',
            'rules'  => 'required|type[string]|min_length[1]|max_length['.AccountForm::RULES['max']['email'].']',
            'errors' => AccountForm::RULES['messages']
        ],
        [
            'field'  => 'password',
            'label'  => 'password',
            'rules'  => 'required|type[string]|min_length[1]|max_length['.AccountForm::RULES['max']['password'].']',
            'errors' => AccountForm::RULES['messages']
        ],
        ['field' => 'remember', 'label' => 'Remember', 'rules' => 'required|type[bool]', 'serverOnly' => true]
    ])]
    #[Route(
        '/api/v1/auth/login',
        name: 'account_login',
        defaults: ['_account_no_bearer_method' => HttpMethod::POST],
        methods: [HttpMethod::POST]
    )]
    public function handle(Request $request): JsonResponse
    {
        try {
            /** @var array{email: string, password: string, remember: bool} $input */
            $input = $request->request->all();
            $tokens = $this->authentication->login($input['email'], $input['password'], $input['remember']);

            return $this->responder->respond($tokens);
        } catch (Throwable $throwable) {
            return $this->responder->respond($throwable);
        }
    }
}
