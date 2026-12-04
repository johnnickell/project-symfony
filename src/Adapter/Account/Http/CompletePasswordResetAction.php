<?php

declare(strict_types=1);

namespace App\Adapter\Account\Http;

use Closure;
use Fight\AccessControl\Application\AccessControl\User\PasswordManagement;
use Fight\AccessControl\Domain\AccessControl\Audit\AnonymousId;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshCredential;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionRepository;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Application\Error\Exception\AuthenticationRequired;
use Fight\Common\Application\Error\Exception\StateConflict;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Throwable;

/**
 * Class CompletePasswordResetAction
 *
 * Redeems one current reset credential and requires a fresh login
 */
final readonly class CompletePasswordResetAction
{
    /**
     * Constructs CompletePasswordResetAction
     *
     * @phpstan-param Closure(): NewPasswordPolicy $policy
     */
    public function __construct(
        private AccountAuthInput $input,
        private Closure $policy,
        private PasswordManagement $passwords,
        private AccountCookies $cookies,
        private RefreshSessionRepository $sessions,
        private SessionResponder $responder
    ) {
    }

    /**
     * Completes reset without issuing a session or affecting an unrelated browser login
     */
    public function handle(#[SensitiveParameter] Request $request): JsonResponse
    {
        try {
            $input = $this->input->redeem($request, activation: false);
            $clear = $this->matchesBrowser($request, $input['user']);
            ($this->policy)()->requireAccepted($input['password']);
            $this->passwords->resetPassword(
                $input['user'],
                $input['credential'],
                $input['password'],
                AnonymousId::generate()
            );

            return $this->responder->respond(null, clear: $clear, acknowledgement: ['completed' => true]);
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
