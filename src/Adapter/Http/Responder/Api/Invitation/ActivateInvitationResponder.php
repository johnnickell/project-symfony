<?php

declare(strict_types=1);

namespace App\Adapter\Http\Responder\Api\Invitation;

use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Response\AccountResponse;
use Fight\AccessControl\Application\AccessControl\User\Security\TokenSet;
use ProjectTooling\OpenApi\OpenApiResponse;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\JsonResponse;
use Throwable;

/**
 * Class ActivateInvitationResponder
 */
final readonly class ActivateInvitationResponder
{
    /**
     * Constructs ActivateInvitationResponder
     */
    public function __construct(private AccountResponse $responses)
    {
    }

    /**
     * Returns the admitted outcome or a sanitized failure
     */
    #[OpenApiResponse('account_activate', 'Access', [...AccountWire::COOKIE_ATTEMPT, 409, 422], setsCookies: true)]
    public function respond(#[SensitiveParameter] TokenSet|Throwable $result): JsonResponse
    {
        if ($result instanceof Throwable) {
            return $this->responses->failure($result);
        }

        return $this->responses->tokens($result, rotate: true);
    }
}
