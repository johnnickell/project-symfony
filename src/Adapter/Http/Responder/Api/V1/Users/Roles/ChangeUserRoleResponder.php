<?php

declare(strict_types=1);

namespace App\Adapter\Http\Responder\Api\V1\Users\Roles;

use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Response\AccountResponse;
use ProjectTooling\OpenApi\OpenApiResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Throwable;

/**
 * Class ChangeUserRoleResponder
 */
final readonly class ChangeUserRoleResponder
{
    /**
     * Constructs ChangeUserRoleResponder
     */
    public function __construct(private AccountResponse $responses)
    {
    }

    /**
     * Returns the acknowledgement or the safe failure
     */
    #[OpenApiResponse('account_user_role_put', null, [...AccountWire::MUTATE, 404])]
    #[OpenApiResponse('account_user_role_delete', null, [...AccountWire::MUTATE, 404])]
    public function respond(?Throwable $failure): JsonResponse
    {
        return $failure === null ? $this->responses->acknowledge() : $this->responses->failure($failure);
    }
}
