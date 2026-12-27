<?php

declare(strict_types=1);

namespace App\Adapter\Http\Responder\Api\V1\Validations;

use App\Adapter\Http\Input\Account\PublicFormSchemas;
use Fight\Common\Application\Error\Exception\ResourceNotFound;
use ProjectTooling\OpenApi\OpenApiResponse;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * Class ReadValidationResponder
 *
 * Presents the private browser form export
 */
final readonly class ReadValidationResponder
{
    /**
     * Constructs ReadValidationResponder
     */
    public function __construct(private PublicFormSchemas $forms)
    {
    }

    /**
     * Returns content-versioned shape rules, not account state or the full API specification
     */
    #[OpenApiResponse('account_form_schema', 'Form', [400, 403, 404, 500])]
    public function respond(string $formName): JsonResponse
    {
        $schema = $this->forms->find($formName) ?? throw new ResourceNotFound();

        return new JsonResponse(['status' => 'success', 'data' => $schema], headers: ['Cache-Control' => 'no-store']);
    }
}
