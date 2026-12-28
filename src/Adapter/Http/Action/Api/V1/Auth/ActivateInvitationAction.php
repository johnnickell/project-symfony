<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api\V1\Auth;

use App\Adapter\Http\Input\Account\NewPasswordPolicy;
use App\Adapter\Http\Input\AccountForm;
use App\Adapter\Http\Input\PasswordReplacementForm;
use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Responder\Api\V1\Auth\ActivateInvitationResponder;
use Closure;
use Fight\AccessControl\Application\AccessControl\User\Authentication\UserAuthentication;
use Fight\AccessControl\Domain\AccessControl\Audit\AnonymousId;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Application\Attribute\JsonBody;
use Fight\Common\Application\Attribute\Validation;
use Fight\Common\Application\Error\Exception\AuthenticationRequired;
use Fight\Common\Application\Error\Exception\StateConflict;
use Fight\Common\Application\HttpFoundation\HttpMethod;
use ProjectTooling\OpenApi\OpenApiOperation;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Throwable;

/**
 * Class ActivateInvitationAction
 *
 * Redeems a delivered invitation and establishes an ordinary session
 */
final readonly class ActivateInvitationAction
{
    /**
     * Constructs ActivateInvitationAction
     *
     * @phpstan-param Closure(): NewPasswordPolicy $policy
     */
    public function __construct(
        private Closure $policy,
        private UserAuthentication $authentication,
        private ActivateInvitationResponder $responder
    ) {
    }

    /**
     * Uses only the checked possession credential and replaces browser cookies on success
     */
    #[OpenApiOperation(
        'account_activate',
        'Redeem an invitation once and open a session.',
        ActivateInvitationResponder::class,
        AccountWire::NONCE,
        body: [
            'user_id'               => AccountWire::UUID,
            'credential'            => AccountWire::ACTIVATION_CREDENTIAL,
            'password'              => AccountWire::NEW_PASSWORD,
            'password_confirmation' => AccountWire::NEW_PASSWORD
        ]
    )]
    #[JsonBody]
    #[Validation(formName: AccountForm::RULES['names']['activation'], rules: [
        ...PasswordReplacementForm::RULES['fields'],
        [
            'field'      => 'user_id',
            'label'      => 'User',
            'rules'      => 'required|type[string]|exact_length[36]|uuid',
            'serverOnly' => true
        ],
        [
            'field'      => 'credential',
            'label'      => 'Activation credential',
            'serverOnly' => true,
            'rules'      => 'required|type[string]|min_length[1]|max_length['.AccountForm::RULES['max']['activate'].']'
        ]
    ])]
    #[Route(
        '/api/v1/auth/activate',
        name: 'account_activate',
        defaults: ['_account_no_bearer_method' => HttpMethod::POST],
        methods: [HttpMethod::POST]
    )]
    public function handle(#[SensitiveParameter] Request $request): JsonResponse
    {
        try {
            /** @var array{user_id: string, credential: string, password: string} $input */
            $input = $request->request->all();
            $user = UserId::fromString($input['user_id']);
            ($this->policy)()->requireAccepted($input['password']);
            $tokens = $this->authentication->activate(
                $user,
                $input['credential'],
                $input['password'],
                false,
                AnonymousId::generate()
            );

            return $this->responder->respond($tokens);
        } catch (AuthenticationRequired | StateConflict) {
            return $this->responder->respond(new StateConflict());
        } catch (Throwable $failure) {
            return $this->responder->respond($failure);
        }
    }
}
