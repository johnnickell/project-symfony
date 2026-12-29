<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api\V1\Validations;

use App\Adapter\Http\Responder\Api\V1\Validations\ReadValidationResponder;
use App\Adapter\Http\Response\AccountResponse;
use App\Adapter\Security\Access\CookieMutationAdmission;
use Fight\Common\Application\HttpFoundation\HttpMethod;
use ProjectTooling\OpenApi\OpenApiOperation;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Throwable;

/**
 * Class ReadValidationAction
 *
 * Serves public account form contracts without account lookup
 */
final readonly class ReadValidationAction
{
    /**
     * Constructs ReadValidationAction
     */
    public function __construct(
        private CookieMutationAdmission $transport,
        private ReadValidationResponder $responder,
        private AccountResponse $failures
    ) {
    }

    /**
     * Checks provenance before returning the requested public form schema
     */
    #[OpenApiOperation(
        'account_form_schema',
        'Read only allowlisted form shape metadata.',
        ReadValidationResponder::class,
        []
    )]
    #[Route(
        '/api/v1/validations/{formName}',
        name: 'account_form_schema',
        defaults: ['_account_no_bearer_method' => HttpMethod::GET],
        methods: [HttpMethod::GET]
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
