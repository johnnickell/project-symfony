<?php

declare(strict_types=1);

namespace App\Adapter\Http\Responder\Api\User;

use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Response\AccountResponse;
use ProjectTooling\OpenApi\OpenApiResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Throwable;

/**
 * Class AssignUserRoleResponder
 */
final readonly class AssignUserRoleResponder
{
    /**
     * Constructs AssignUserRoleResponder
     */
    public function __construct(private AccountResponse $responses)
    {
    }

    /**
     * Returns the acknowledgement or the safe failure
     */
    #[OpenApiResponse('account_user_role_put', null, [...AccountWire::MUTATE, 404])]
    public function respond(?Throwable $failure): JsonResponse
    {
        return $failure === null ? $this->responses->acknowledge() : $this->responses->failure($failure);
    }
}
