<?php

declare(strict_types=1);

namespace App\Adapter\Http\Responder\Api\V1\Auth\PasswordReset;

use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Response\AccountResponse;
use ProjectTooling\OpenApi\OpenApiResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Throwable;

/**
 * Class CompletePasswordResetResponder
 */
final readonly class CompletePasswordResetResponder
{
    /**
     * Constructs CompletePasswordResetResponder
     */
    public function __construct(private AccountResponse $responses)
    {
    }

    /**
     * Returns the admitted outcome or a sanitized failure
     */
    #[OpenApiResponse(
        'account_password_reset_complete',
        ['completed' => AccountWire::CONFIRMED],
        [...AccountWire::COOKIE_ATTEMPT, 409, 422],
        setsCookies: true
    )]
    public function respond(?Throwable $result, bool $clear = false): JsonResponse
    {
        if ($result instanceof Throwable) {
            return $this->responses->failure($result, $clear);
        }

        return $this->responses->acknowledge(['completed' => true], clear: $clear);
    }
}
