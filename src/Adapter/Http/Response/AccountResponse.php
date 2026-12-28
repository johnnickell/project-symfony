<?php

declare(strict_types=1);

namespace App\Adapter\Http\Response;

use App\Adapter\Http\Account\CurrentSessionConflict;
use App\Adapter\Http\Input\Account\NewPasswordRejected;
use App\Adapter\Http\Input\PasswordReplacementForm;
use App\Adapter\Security\Access\AccountCookies;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\AccessControl\Application\AccessControl\User\Security\TokenSet;
use Fight\AccessControl\Domain\AccessControl\User\Exception\CurrentPasswordMismatch;
use Fight\Common\Adapter\Http\Error\SafeHttpDiagnostics;
use Fight\Common\Adapter\Http\Error\SafeHttpErrorPolicy;
use Fight\Common\Adapter\Http\Error\SafeHttpMetadata;
use Fight\Common\Adapter\Http\Error\SafeHttpPresentation;
use Fight\Common\Adapter\Validation\PublicFormValidationFailed;
use Fight\Common\Application\Error\Exception\RuleViolation;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\JsonResponse;
use Throwable;

/**
 * Class AccountResponse
 *
 * Formats common account envelopes and applies scoped cookie changes.
 */
final readonly class AccountResponse
{
    /**
     * Constructs AccountResponse
     */
    public function __construct(
        private AccountCookies $accountCookies,
        private Clock $clock,
        private SafeHttpErrorPolicy $safeHttpErrorPolicy,
        private SafeHttpDiagnostics $safeHttpDiagnostics
    ) {
    }

    /**
     * Renders a sanitized account error
     */
    public function failure(Throwable $failure, bool $clear = false): JsonResponse
    {
        $currentPasswordMismatch = $failure instanceof CurrentPasswordMismatch;
        $presentation = match (true) {
            $failure instanceof PublicFormValidationFailed => new SafeHttpPresentation(data: [
                'fields' => array_combine(
                    array_map(static fn (string $field): string => 'body.'.$field, array_keys($failure->getErrors())),
                    $failure->getErrors()
                )
            ]),
            $currentPasswordMismatch => new SafeHttpPresentation(
                data: ['fields' => ['body.current_password' => ['Current password is incorrect.']]]
            ),
            $failure instanceof NewPasswordRejected => new SafeHttpPresentation(
                data: ['fields' => ['body.password' => [PasswordReplacementForm::RULES['guidance']]]]
            ),
            $failure instanceof CurrentSessionConflict => new SafeHttpPresentation(data: [
                'message' => 'Use Logout for the current session.', 'intent' => 'use_logout'
            ]),
            $this->safeHttpErrorPolicy->status($failure) === 401 => new SafeHttpPresentation(
                metadata: new SafeHttpMetadata(challenge: 'Bearer')
            ),
            default => null,
        };
        $category = $currentPasswordMismatch ? new RuleViolation() : $failure;
        [$status, $envelope, $headers] = $this->safeHttpErrorPolicy->present($category, $presentation);
        if ($status >= 500) {
            $this->safeHttpDiagnostics->report($failure);
        }

        return $this->finish(new JsonResponse($envelope->toArray(), $status, $headers), $clear);
    }

    /**
     * Returns the scoped acknowledgement without exposing grant or session material
     *
     * @param array{accepted: true}|array{completed: true}|array{changed: true}|array{revision: string}|null $data
     */
    public function acknowledge(?array $data = null, bool $clear = false): JsonResponse
    {
        return $this->finish(new JsonResponse(['status' => 'success', 'data' => $data]), $clear);
    }

    /**
     * Returns memory-only access data and refresh cookies
     */
    public function tokens(#[SensitiveParameter] TokenSet $tokens, bool $rotate = false): JsonResponse
    {
        $expiry = $tokens->getAccessTokenExpiresAt()->getTimestamp();
        $response = new JsonResponse(['status' => 'success', 'data' => [
            'access_token' => $tokens->getAccessToken()->toString(),
            'issued_at'    => $expiry - 900,
            'expires_at'   => $expiry
        ]]);
        $response->headers->setCookie($this->accountCookies->refresh($tokens, $this->clock->now()));
        if ($rotate) {
            $response->headers->setCookie($this->accountCookies->newNonce());
        }

        return $this->finish($response, false);
    }

    /**
     * Disables caching and expires browser cookies only when requested by the operation
     */
    private function finish(JsonResponse $response, bool $clear): JsonResponse
    {
        $response->headers->set('Cache-Control', 'no-store');
        if ($clear) {
            foreach ($this->accountCookies->expired() as $cookie) {
                $response->headers->setCookie($cookie);
            }
        }

        return $response;
    }
}
