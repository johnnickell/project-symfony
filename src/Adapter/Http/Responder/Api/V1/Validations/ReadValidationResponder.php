<?php

declare(strict_types=1);

namespace App\Adapter\Http\Responder\Api\V1\Validations;

use Fight\Common\Application\Error\Exception\ResourceNotFound;
use ProjectTooling\OpenApi\OpenApiResponse;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * Class ReadValidationResponder
 *
 * Presents the private browser form export
 */
final readonly class ReadValidationResponder
{
    public const string DIRECTORY = 'var/storage/validations';

    /**
     * Constructs ReadValidationResponder
     */
    public function __construct(private string $directory, private Filesystem $filesystem)
    {
    }

    /**
     * Returns content-versioned shape rules, not account state or the full API specification
     */
    #[OpenApiResponse('account_form_schema', 'Form', [400, 403, 404, 500])]
    public function respond(string $formName): JsonResponse
    {
        $file = $this->directory.'/'.$formName.'.validations.json';
        if (preg_match('/\A[a-z][a-z0-9_]{0,63}\z/', $formName) !== 1 || !$this->filesystem->exists($file)) {
            throw new ResourceNotFound();
        }

        $schema = json_decode($this->filesystem->readFile($file), true, flags: JSON_THROW_ON_ERROR);

        return new JsonResponse(['status' => 'success', 'data' => $schema], headers: ['Cache-Control' => 'no-store']);
    }
}
