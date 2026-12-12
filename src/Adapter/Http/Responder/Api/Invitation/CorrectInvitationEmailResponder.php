<?php

declare(strict_types=1);

namespace App\Adapter\Http\Responder\Api\Invitation;

use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Response\AccountResponse;
use ProjectTooling\OpenApi\OpenApiResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Throwable;

/**
 * Class CorrectInvitationEmailResponder
 */
final readonly class CorrectInvitationEmailResponder
{
    /**
     * Constructs CorrectInvitationEmailResponder
     */
    public function __construct(private AccountResponse $responses)
    {
    }

    /**
     * Returns the acknowledgement or safe failure
     */
    #[OpenApiResponse('account_invitation_email', null, [...AccountWire::MUTATE, 429, 503])]
    public function respond(?Throwable $failure): JsonResponse
    {
        return $failure === null ? $this->responses->acknowledge() : $this->responses->failure($failure);
    }
}
