<?php

declare(strict_types=1);

namespace App\Adapter\Account\Http;

use Closure;
use Fight\AccessControl\Application\AccessControl\User\PasswordManagement;
use Fight\AccessControl\Domain\AccessControl\Authorization\AuthenticatedUserPrincipal;
use Fight\AccessControl\Domain\AccessControl\Authorization\Exception\PrincipalResolutionException;
use Fight\Common\Application\Error\Exception\AuthenticationRequired;
use Fight\Common\Application\Error\Exception\StateConflict;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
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
        private AccountAuthInput $input,
        private Closure $principals,
        private Closure $policy,
        private PasswordManagement $passwords,
        private SessionResponder $responder
    ) {
    }

    /**
     * Requires fresh server authority and delegates current-password proof to the package
     */
    public function handle(#[SensitiveParameter] Request $request): JsonResponse
    {
        try {
            $input = $this->input->changePassword($request);
            $id = ($this->principals)()->getUserId();
            ($this->policy)()->requireAccepted($input['password']);
            try {
                $this->passwords->changePassword($id, $input['current'], $input['password']);
            } catch (AuthenticationRequired) {
                throw new StateConflict();
            }

            return $this->responder->respond(null, clear: true, acknowledgement: ['changed' => true]);
        } catch (PrincipalResolutionException) {
            return $this->responder->respond(new AuthenticationRequired());
        } catch (Throwable $failure) {
            return $this->responder->respond($failure);
        }
    }
}
