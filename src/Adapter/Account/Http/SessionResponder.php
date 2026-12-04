<?php

declare(strict_types=1);

namespace App\Adapter\Account\Http;

use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\AccessControl\Application\AccessControl\User\Security\TokenSet;
use Fight\Common\Adapter\Http\Error\SafeHttpErrorPolicy;
use Fight\Common\Adapter\Http\Error\SafeHttpMetadata;
use Fight\Common\Adapter\Http\Error\SafeHttpPresentation;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\JsonResponse;
use Throwable;

/**
 * Class SessionResponder
 *
 * Presents safe account outcomes and the scoped cookie changes they require
 */
final readonly class SessionResponder
{
    /**
     * Constructs SessionResponder
     */
    public function __construct(
        private AccountCookies $cookies,
        private Clock $clock,
        private SafeHttpErrorPolicy $errors
    ) {
    }

    /**
     * Sends only memory access data, a credential acknowledgement or a sanitized failure
     *
     * @phpstan-param array{accepted: true}|array{completed: true}|array{changed: true}|null $acknowledgement
     */
    public function respond(
        #[SensitiveParameter] TokenSet|Throwable|null $result,
        bool $rotate = false,
        bool $clear = false,
        ?array $acknowledgement = null
    ): JsonResponse {
        if ($result instanceof Throwable) {
            $challenge = new SafeHttpPresentation(metadata: new SafeHttpMetadata(challenge: 'Bearer'));
            $presentation = match (true) {
                $result instanceof NewPasswordRejected => new SafeHttpPresentation(
                    data: ['fields' => ['body.password' => [NewPasswordPolicy::RULES['guidance']]]]
                ),
                $result instanceof CurrentSessionConflict => new SafeHttpPresentation(data: [
                    'message' => 'Use Logout for the current session.', 'intent' => 'use_logout'
                ]),
                $this->errors->status($result) === 401 => $challenge,
                default => null,
            };
            [$status, $envelope, $headers] = $this->errors->present($result, $presentation);
            $response = new JsonResponse($envelope->toArray(), $status, $headers);
        } else {
            $expiry = $result?->getAccessTokenExpiresAt()->getTimestamp();
            $response = new JsonResponse([
                'status' => 'success',
                'data'   => $result === null ? $acknowledgement : [
                    'access_token' => $result->getAccessToken()->toString(),
                    'issued_at'    => (int) $expiry - 900,
                    'expires_at'   => $expiry
                ]
            ]);
        }

        $response->headers->set('Cache-Control', 'no-store');
        if ($result instanceof TokenSet) {
            $response->headers->setCookie($this->cookies->refresh($result, $this->clock->now()));
            if ($rotate) {
                $response->headers->setCookie($this->cookies->newNonce());
            }
        } elseif ($clear) {
            foreach ($this->cookies->expired() as $cookie) {
                $response->headers->setCookie($cookie);
            }
        }

        return $response;
    }
}
