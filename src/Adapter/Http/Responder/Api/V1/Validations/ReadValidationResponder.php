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
        if (preg_match('/\A[a-z][a-z0-9_]{0,63}\z/', $formName) !== 1) {
            throw new ResourceNotFound();
        }

        // Fight Common holds an exclusive lock on this parent during publication.
        $parent = @fopen(dirname($this->directory), 'rb');
        try {
            if ($parent === false || !flock($parent, LOCK_SH)) {
                throw new ResourceNotFound();
            }

            clearstatcache(true, $file);
            if (!$this->filesystem->exists($file)) {
                throw new ResourceNotFound();
            }

            $json = $this->filesystem->readFile($file);
        } finally {
            if ($parent !== false) {
                fclose($parent);
            }
        }

        $schema = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

        return new JsonResponse(['status' => 'success', 'data' => $schema], headers: ['Cache-Control' => 'no-store']);
    }
}
