<?php

declare(strict_types=1);

namespace ProjectTooling\OpenApi;

use Attribute;

/**
 * Class OpenApiResponse
 *
 * Describes a Responder's envelope, including failures the client must handle for that route.
 */
#[Attribute(Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
final readonly class OpenApiResponse
{
    /**
     * Constructs OpenApiResponse
     *
     * @param string $route
     * @param array<string, mixed>|string|null $data
     * @param integer[] $errors
     * @param integer $status
     * @param boolean $setsCookies
     * @param array<int, array<string, mixed>> $special
     */
    public function __construct(
        public string $route,
        public array|string|null $data,
        public array $errors,
        public int $status = 200,
        public bool $setsCookies = false,
        public array $special = []
    ) {
    }
}
