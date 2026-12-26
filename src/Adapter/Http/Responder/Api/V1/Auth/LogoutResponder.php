<?php

declare(strict_types=1);

namespace App\Adapter\Http\Responder\Api\V1\Auth;

use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Response\AccountResponse;
use ProjectTooling\OpenApi\OpenApiResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Throwable;

/**
 * Class LogoutResponder
 */
final readonly class LogoutResponder
{
    /**
     * Constructs LogoutResponder
     */
    public function __construct(private AccountResponse $responses)
    {
    }

    /**
     * Returns the admitted outcome or a sanitized failure
     */
    #[OpenApiResponse('account_logout', null, [...AccountWire::COOKIE_ATTEMPT, 409], setsCookies: true)]
    public function respond(?Throwable $result, bool $clear = false): JsonResponse
    {
        if ($result instanceof Throwable) {
            return $this->responses->failure($result, $clear);
        }

        return $this->responses->acknowledge(clear: $clear);
    }
}
