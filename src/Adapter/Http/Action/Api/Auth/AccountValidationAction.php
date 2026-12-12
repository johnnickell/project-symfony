<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api\Auth;

use App\Adapter\Http\Responder\Api\Auth\AccountValidationResponder;
use App\Adapter\Http\Response\AccountResponse;
use App\Adapter\Http\Security\Account\CookieMutationAdmission;
use ProjectTooling\OpenApi\OpenApiOperation;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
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
        private AccountResponse $failures
    ) {
    }

    /**
     * Checks provenance before returning the requested public form schema
     */
    #[OpenApiOperation(
        'account_form_schema',
        'Read only allowlisted form shape metadata.',
        AccountValidationResponder::class,
        []
    )]
    #[Route(
        '/api/v1/validations/{formName}',
        name: 'account_form_schema',
        defaults: ['_account_no_bearer_method' => 'GET'],
        methods: ['GET']
    )]
    public function handle(Request $request, string $formName): JsonResponse
    {
        try {
            $this->transport->assertRead($request);

            return $this->responder->respond($formName);
        } catch (Throwable $throwable) {
            return $this->failures->failure($throwable);
        }
    }
}
