<?php

declare(strict_types=1);

namespace App\Adapter\Http\Responder\Api;

use App\Adapter\Http\Account\CurrentSessionConflict;
use App\Adapter\Http\Input\Account\NewPasswordPolicy;
use App\Adapter\Http\Input\Account\NewPasswordRejected;
use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Security\Account\AccountCookies;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\AccessControl\Application\AccessControl\User\Security\TokenSet;
use Fight\Common\Adapter\Http\Error\SafeHttpErrorPolicy;
use Fight\Common\Adapter\Http\Error\SafeHttpMetadata;
use Fight\Common\Adapter\Http\Error\SafeHttpPresentation;
use ProjectTooling\OpenApi\OpenApiResponse;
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
    #[OpenApiResponse('account_login', 'Access', [...AccountWire::COOKIE_ATTEMPT, 401], setsCookies: true)]
    #[OpenApiResponse('account_activate', 'Access', [...AccountWire::COOKIE_ATTEMPT, 409, 422], setsCookies: true)]
    #[OpenApiResponse('account_refresh', 'Access', [...AccountWire::COOKIE_ATTEMPT, 401, 409], setsCookies: true)]
    #[OpenApiResponse('account_logout', null, [...AccountWire::COOKIE_ATTEMPT, 409], setsCookies: true)]
    #[OpenApiResponse(
        'account_password_reset',
        ['accepted' => AccountWire::CONFIRMED],
        AccountWire::COOKIE_ATTEMPT
    )]
    #[OpenApiResponse(
        'account_password_reset_complete',
        ['completed' => AccountWire::CONFIRMED],
        [...AccountWire::COOKIE_ATTEMPT, 409, 422],
        setsCookies: true
    )]
    #[OpenApiResponse(
        'account_password_change',
        ['changed' => AccountWire::CONFIRMED],
        [...AccountWire::MUTATE, 422, 429],
        setsCookies: true
    )]
    #[OpenApiResponse('account_revoke_own_session', null, AccountWire::MUTATE)]
    #[OpenApiResponse('account_revoke_other_session', null, AccountWire::MUTATE)]
    #[OpenApiResponse('account_invitation_retry', null, [...AccountWire::MUTATE, 429, 503])]
    #[OpenApiResponse('account_invitation_resend', null, [...AccountWire::MUTATE, 429, 503])]
    #[OpenApiResponse('account_invitation_email', null, [...AccountWire::MUTATE, 429, 503])]
    #[OpenApiResponse('account_user_disable', null, [...AccountWire::MUTATE, 404])]
    #[OpenApiResponse('account_user_enable', null, [...AccountWire::MUTATE, 404])]
    #[OpenApiResponse('account_user_restore', null, [...AccountWire::MUTATE, 404])]
    #[OpenApiResponse('account_user_role_put', null, [...AccountWire::MUTATE, 404])]
    #[OpenApiResponse('account_user_role_delete', null, [...AccountWire::MUTATE, 404])]
    #[OpenApiResponse(
        'account_role_remove',
        null,
        [...AccountWire::MUTATE, 404],
        special: [409 => AccountWire::ROLE_CONFLICT]
    )]
    #[OpenApiResponse(
        'account_role_grant',
        null,
        [...AccountWire::MUTATE, 404],
        special: [409 => AccountWire::ROLE_CONFLICT]
    )]
    #[OpenApiResponse(
        'account_role_revoke',
        null,
        [...AccountWire::MUTATE, 404],
        special: [409 => AccountWire::ROLE_CONFLICT]
    )]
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
