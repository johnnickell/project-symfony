<?php

declare(strict_types=1);

namespace App\Adapter\Account\Http;

use Closure;
use Fight\AccessControl\Application\AccessControl\User\Authentication\UserAuthentication;
use Fight\AccessControl\Domain\AccessControl\Audit\AnonymousId;
use Fight\Common\Application\Error\Exception\AuthenticationRequired;
use Fight\Common\Application\Error\Exception\StateConflict;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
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
        private AccountAuthInput $input,
        private Closure $policy,
        private UserAuthentication $authentication,
        private SessionResponder $responder
    ) {
    }

    /**
     * Uses only the checked possession credential and replaces browser cookies on success
     */
    public function handle(#[SensitiveParameter] Request $request): JsonResponse
    {
        try {
            $input = $this->input->redeem($request, activation: true);
            ($this->policy)()->requireAccepted($input['password']);
            $tokens = $this->authentication->activate(
                $input['user'],
                $input['credential'],
                $input['password'],
                false,
                AnonymousId::generate()
            );

            return $this->responder->respond($tokens, rotate: true);
        } catch (AuthenticationRequired | StateConflict) {
            return $this->responder->respond(new StateConflict());
        } catch (Throwable $failure) {
            return $this->responder->respond($failure);
        }
    }
}
