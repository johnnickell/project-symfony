<?php

declare(strict_types=1);

namespace App\Adapter\Account\Http;

use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\Common\Application\Error\Exception\InvalidInput;
use Fight\Common\Application\Error\Exception\PermissionDenied;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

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
