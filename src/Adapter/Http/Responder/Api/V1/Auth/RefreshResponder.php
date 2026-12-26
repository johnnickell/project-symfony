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
 * Class RefreshResponder
 */
final readonly class RefreshResponder
{
    /**
     * Constructs RefreshResponder
     */
    public function __construct(private AccountResponse $responses)
    {
    }

    /**
     * Returns the admitted outcome or a sanitized failure
     */
    #[OpenApiResponse('account_refresh', 'Access', [...AccountWire::COOKIE_ATTEMPT, 401, 409], setsCookies: true)]
    public function respond(#[SensitiveParameter] TokenSet|Throwable $result, bool $clear = false): JsonResponse
    {
        if ($result instanceof Throwable) {
            return $this->responses->failure($result, $clear);
        }

        return $this->responses->tokens($result);
    }
}
