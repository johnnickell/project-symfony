<?php

declare(strict_types=1);

namespace App\Adapter\Http\Responder\Api\V1\Auth\Password;

use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Response\AccountResponse;
use ProjectTooling\OpenApi\OpenApiResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Throwable;

/**
 * Class ChangePasswordResponder
 */
final readonly class ChangePasswordResponder
{
    /**
     * Constructs ChangePasswordResponder
     */
    public function __construct(private AccountResponse $responses)
    {
    }

    /**
     * Returns the admitted outcome or a sanitized failure
     */
    #[OpenApiResponse(
        'account_password_change',
        ['changed' => AccountWire::CONFIRMED],
        [...AccountWire::MUTATE, 422, 429],
        setsCookies: true,
        special: [422 => ['$ref' => '#/components/schemas/PasswordChangeValidationFail']]
    )]
    public function respond(?Throwable $result): JsonResponse
    {
        if ($result instanceof Throwable) {
            return $this->responses->failure($result);
        }

        return $this->responses->acknowledge(['changed' => true], clear: true);
    }
}
