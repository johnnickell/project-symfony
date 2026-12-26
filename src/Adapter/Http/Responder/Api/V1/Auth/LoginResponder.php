<?php

declare(strict_types=1);

namespace App\Adapter\Http\Responder\Api\V1\Auth;

use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Response\AccountResponse;
use Fight\AccessControl\Application\AccessControl\User\Security\TokenSet;
use ProjectTooling\OpenApi\OpenApiResponse;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\JsonResponse;
use Throwable;

/**
 * Class LoginResponder
 */
final readonly class LoginResponder
{
    /**
     * Constructs LoginResponder
     */
    public function __construct(private AccountResponse $responses)
    {
    }

    /**
     * Returns the admitted outcome or a sanitized failure
     */
    #[OpenApiResponse('account_login', 'Access', [...AccountWire::COOKIE_ATTEMPT, 401], setsCookies: true)]
    public function respond(#[SensitiveParameter] TokenSet|Throwable $result): JsonResponse
    {
        if ($result instanceof Throwable) {
            return $this->responses->failure($result);
        }

        return $this->responses->tokens($result, rotate: true);
    }
}
