<?php

declare(strict_types=1);

namespace App\Adapter\Account\Http;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Throwable;

/**
 * Class AccountValidationAction
 *
 * Serves public account form contracts without account lookup
 */
final readonly class AccountValidationAction
{
    /**
     * Constructs AccountValidationAction
     */
    public function __construct(
        private CookieMutationAdmission $transport,
        private AccountValidationResponder $responder,
        private SessionResponder $failures
    ) {
    }

    /**
     * Checks provenance before returning the requested public form schema
     */
    public function handle(Request $request, string $formName): JsonResponse
    {
        try {
            $this->transport->assertRead($request);

            return $this->responder->respond($formName);
        } catch (Throwable $throwable) {
            return $this->failures->respond($throwable);
        }
    }
}
