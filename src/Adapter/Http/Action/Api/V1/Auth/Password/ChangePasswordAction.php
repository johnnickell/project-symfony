<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api\V1\Auth\Password;

use App\Adapter\Http\Input\Account\NewPasswordPolicy;
use App\Adapter\Http\Input\AccountForm;
use App\Adapter\Http\Input\PasswordReplacementForm;
use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Responder\Api\V1\Auth\Password\ChangePasswordResponder;
use Closure;
use Fight\AccessControl\Application\AccessControl\User\PasswordManagement;
use Fight\AccessControl\Domain\AccessControl\Authorization\AuthenticatedUserPrincipal;
use Fight\AccessControl\Domain\AccessControl\Authorization\Exception\PrincipalResolutionException;
use Fight\Common\Application\Attribute\JsonBody;
use Fight\Common\Application\Attribute\Validation;
use Fight\Common\Application\Error\Exception\AuthenticationRequired;
use Fight\Common\Application\HttpFoundation\HttpMethod;
use ProjectTooling\OpenApi\OpenApiOperation;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Throwable;

/**
 * Class ChangePasswordAction
 *
 * Changes only the current authenticated owner's password and ends all of their sessions
 */
final readonly class ChangePasswordAction
{
    /**
     * Constructs ChangePasswordAction
     *
     * @phpstan-param Closure(): AuthenticatedUserPrincipal $principals
     * @phpstan-param Closure(): NewPasswordPolicy $policy
     */
    public function __construct(
        private Closure $principals,
        private Closure $policy,
        private PasswordManagement $passwords,
        private ChangePasswordResponder $responder
    ) {
    }

    /**
     * Requires fresh server authority and delegates current-password proof to the package
     */
    #[OpenApiOperation(
        'account_password_change',
        'Change the current password and revoke sessions.',
        ChangePasswordResponder::class,
        AccountWire::BEARER,
        body: [
            'current_password'      => AccountWire::CURRENT_PASSWORD,
            'password'              => AccountWire::NEW_PASSWORD,
            'password_confirmation' => AccountWire::NEW_PASSWORD
        ]
    )]
    #[JsonBody]
    #[Validation(formName: AccountForm::RULES['names']['change'], rules: [
        [
            'field'  => 'current_password',
            'label'  => 'currentPassword',
            'rules'  => 'required|type[string]|min_length[1]|max_length['.AccountForm::RULES['max']['password'].']',
            'errors' => AccountForm::RULES['messages']
        ],
        ...PasswordReplacementForm::RULES['fields']
    ])]
    #[Route(
        '/api/v1/auth/password/change',
        name: 'account_password_change',
        methods: [HttpMethod::POST]
    )]
    public function handle(#[SensitiveParameter] Request $request): JsonResponse
    {
        try {
            /** @var array{current_password: string, password: string} $input */
            $input = $request->request->all();
            $id = ($this->principals)()->getUserId();
            ($this->policy)()->requireAccepted($input['password']);
            $this->passwords->changePassword($id, $input['current_password'], $input['password']);

            return $this->responder->respond(null);
        } catch (PrincipalResolutionException) {
            return $this->responder->respond(new AuthenticationRequired());
        } catch (Throwable $failure) {
            return $this->responder->respond($failure);
        }
    }
}
