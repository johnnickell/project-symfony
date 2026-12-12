<?php

declare(strict_types=1);

namespace App\Adapter\Http\Responder\Api\Session;

use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Response\AccountResponse;
use ProjectTooling\OpenApi\OpenApiResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Throwable;

/**
 * Class RevokeUserSessionResponder
 */
final readonly class RevokeUserSessionResponder
{
    /**
     * Constructs RevokeUserSessionResponder
     */
    public function __construct(private AccountResponse $responses)
    {
    }

    /**
     * Returns the operation result or safe failure
     */
    #[OpenApiResponse('account_revoke_other_session', null, AccountWire::MUTATE)]
    public function respond(?Throwable $result): JsonResponse
    {
        return $result === null ? $this->responses->acknowledge() : $this->responses->failure($result);
    }
}
