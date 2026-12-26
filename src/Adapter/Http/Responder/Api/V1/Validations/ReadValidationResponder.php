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
 * Presents the browser form metadata generated during container compilation
 *
 * @phpstan-import-type Forms from PublicFormSchemas
 */
final readonly class ReadValidationResponder
{
    /**
     * Constructs ReadValidationResponder
     *
     * @param array $forms
     *
     * @phpstan-param Forms $forms
     */
    public function __construct(private array $forms)
    {
    }

    /**
     * Returns content-versioned shape rules, not account state or the full API specification
     */
    #[OpenApiResponse('account_form_schema', 'Form', [400, 403, 404, 500])]
    public function respond(string $formName): JsonResponse
    {
        $fields = $this->forms[$formName] ?? throw new ResourceNotFound();
        $schema = ['schema_version' => 1, 'form_name' => $formName, 'fields' => $fields];
        $schema['revision'] = hash('sha256', json_encode($schema, JSON_THROW_ON_ERROR));

        return new JsonResponse(['status' => 'success', 'data' => $schema], headers: ['Cache-Control' => 'no-store']);
    }
}
