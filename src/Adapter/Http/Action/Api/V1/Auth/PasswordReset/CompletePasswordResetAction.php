<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api\V1\Auth\PasswordReset;

use App\Adapter\Http\Input\Account\NewPasswordPolicy;
use App\Adapter\Http\Input\AccountForm;
use App\Adapter\Http\Input\PasswordReplacementForm;
use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Responder\Api\V1\Auth\PasswordReset\CompletePasswordResetResponder;
use App\Adapter\Security\Access\AccountCookies;
use Closure;
use Fight\AccessControl\Application\AccessControl\User\PasswordManagement;
use Fight\AccessControl\Domain\AccessControl\Audit\AnonymousId;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshCredential;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionRepository;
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
 * Class CompletePasswordResetAction
 *
 * Redeems one current reset credential and requires a fresh login
 */
final readonly class CompletePasswordResetAction
{
    private const int FIRST_EXCESS_BYTE = AccountForm::RULES['max']['reset'] + 1;

    /**
     * Constructs CompletePasswordResetAction
     *
     * @phpstan-param Closure(): NewPasswordPolicy $policy
     */
    public function __construct(
        private Closure $policy,
        private PasswordManagement $passwords,
        private AccountCookies $cookies,
        private RefreshSessionRepository $sessions,
        private CompletePasswordResetResponder $responder
    ) {
    }

    /**
     * Completes reset without issuing a session or affecting an unrelated browser login
     */
    #[OpenApiOperation(
        'account_password_reset_complete',
        'Redeem a reset once and revoke sessions.',
        CompletePasswordResetResponder::class,
        AccountWire::NONCE,
        body: [
            'user_id'               => AccountWire::UUID,
            'credential'            => AccountWire::RESET_CREDENTIAL,
            'password'              => AccountWire::NEW_PASSWORD,
            'password_confirmation' => AccountWire::NEW_PASSWORD
        ]
    )]
    #[JsonBody]
    #[Validation(formName: AccountForm::RULES['names']['completion'], rules: [
        ...PasswordReplacementForm::RULES['fields'],
        [
            'field'      => 'user_id',
            'label'      => 'User',
            'rules'      => 'required|type[string]|exact_length[36]|uuid',
            'serverOnly' => true
        ],
        [
            'field'      => 'credential',
            'label'      => 'Reset credential',
            // Reject a byte beyond the limit; Common's length rule counts characters.
            'rules'      => 'required|type[string]|min_length[1]|match[/\A(?!.{'.self::FIRST_EXCESS_BYTE.'})/s]',
            'serverOnly' => true
        ]
    ])]
    #[Route(
        '/api/v1/auth/password-reset/complete',
        name: 'account_password_reset_complete',
        defaults: ['_account_no_bearer_method' => HttpMethod::POST],
        methods: [HttpMethod::POST]
    )]
    public function handle(#[SensitiveParameter] Request $request): JsonResponse
    {
        try {
            /** @var array{user_id: string, credential: string, password: string} $input */
            $input = $request->request->all();
            $user = UserId::fromString($input['user_id']);
            $clear = $this->matchesBrowser($request, $user);
            ($this->policy)()->requireAccepted($input['password']);
            $this->passwords->resetPassword(
                $user,
                $input['credential'],
                $input['password'],
                AnonymousId::generate()
            );

            return $this->responder->respond(null, clear: $clear);
        } catch (AuthenticationRequired | StateConflict) {
            return $this->responder->respond(new StateConflict());
        } catch (Throwable $failure) {
            return $this->responder->respond($failure);
        }
    }

    /**
     * Uses matching cookie ownership for cleanup only, never to authorize reset
     */
    private function matchesBrowser(#[SensitiveParameter] Request $request, UserId $target): bool
    {
        $raw = $this->cookies->credential($request);
        if ($raw === null) {
            return false;
        }

        $credential = RefreshCredential::fromString($raw);
        $session = $this->sessions->getByCredential($credential) ?? $this->sessions->getByUsedCredential($credential);

        return $session !== null && $session->getUserId()->equals($target);
    }
}
