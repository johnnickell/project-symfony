<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api\V1\Auth;

use App\Adapter\Http\Responder\Api\V1\Auth\CsrfBootstrapResponder;
use App\Adapter\Security\Access\AccountCookies;
use App\Adapter\Security\Access\CookieMutationAdmission;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\Common\Application\Error\Exception\InvalidInput;
use Fight\Common\Application\Error\Exception\PermissionDenied;
use Fight\Common\Application\HttpFoundation\HttpMethod;
use ProjectTooling\OpenApi\OpenApiOperation;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Class CsrfBootstrapAction
 *
 * Issues an origin-bound proof without authenticating or reading any live account
 */
final readonly class CsrfBootstrapAction
{
    /**
     * Constructs CsrfBootstrapAction
     */
    public function __construct(
        private CookieMutationAdmission $admission,
        private AccountCookies $cookies,
        private Clock $clock,
        private CsrfBootstrapResponder $responder
    ) {
    }

    /**
     * Validates the request and presents the proof with a new nonce only when necessary
     */
    #[OpenApiOperation(
        'account_csrf',
        'Get a short-lived nonce-bound proof; not authentication.',
        CsrfBootstrapResponder::class,
        []
    )]
    #[Route(
        '/api/v1/auth/csrf',
        name: 'account_csrf',
        defaults: ['_account_no_bearer_method' => HttpMethod::GET],
        methods: [HttpMethod::GET]
    )]
    public function handle(Request $request): JsonResponse
    {
        try {
            $nonce = $this->admission->bootstrapNonce($request);
        } catch (PermissionDenied | InvalidInput $failure) {
            return $this->responder->respond($failure);
        }

        $new = $nonce === null ? $this->cookies->newNonce() : null;
        $nonce ??= $new?->getValue() ?? '';

        return $this->responder->respond(
            $this->admission->issueProof($nonce, $this->clock->now()->getTimestamp()),
            $new
        );
    }
}
