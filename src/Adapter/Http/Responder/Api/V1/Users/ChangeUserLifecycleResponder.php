<?php

declare(strict_types=1);

namespace App\Adapter\Http\Responder\Api\V1\Users;

use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Response\AccountResponse;
use Fight\Common\Application\Error\Exception\ResourceNotFound;
use Fight\Common\Application\Error\Exception\StateConflict;
use ProjectTooling\OpenApi\OpenApiResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Throwable;

/**
 * Class ChangeUserLifecycleResponder
 */
final readonly class ChangeUserLifecycleResponder
{
    /**
     * Constructs ChangeUserLifecycleResponder
     */
    public function __construct(private AccountResponse $responses)
    {
    }

    /**
     * Returns the acknowledgement or the safe failure
     */
    #[OpenApiResponse('account_user_disable', null, [...AccountWire::MUTATE, 404])]
    #[OpenApiResponse('account_user_enable', null, [...AccountWire::MUTATE, 404])]
    #[OpenApiResponse('account_user_restore', null, [...AccountWire::MUTATE, 404])]
    public function respond(?Throwable $failure): JsonResponse
    {
        if ($failure instanceof ResourceNotFound) {
            $failure = new StateConflict();
        }

        return $failure === null ? $this->responses->acknowledge() : $this->responses->failure($failure);
    }
}
