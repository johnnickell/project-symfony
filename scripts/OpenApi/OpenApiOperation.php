<?php

declare(strict_types=1);

namespace ProjectTooling\OpenApi;

use Attribute;

/**
 * Class OpenApiOperation
 *
 * Documents one Symfony route on the handle method that serves it.
 */
#[Attribute(Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
final readonly class OpenApiOperation
{
    /**
     * Constructs OpenApiOperation
     *
     * @param string $route
     * @param string $summary
     * @param class-string $responder
     * @param array<string, list<string>> $security
     * @param array<string, mixed>|null $body
     * @param list<string>|null $required
     * @param list<array<string, mixed>> $parameters
     */
    public function __construct(
        public string $route,
        public string $summary,
        public string $responder,
        public array $security,
        public ?array $body = null,
        public ?array $required = null,
        public array $parameters = []
    ) {
    }
}
