<?php

declare(strict_types=1);

namespace App\Adapter\Http\Input\Account;

use Symfony\Component\Filesystem\Filesystem;

/**
 * Class PublicFormSchemas
 *
 * Reads exported metadata and limits HTTP field errors to published messages
 *
 * @phpstan-type Schema array{
 *     schema_version: int, form_name: string, revision: string,
 *     fields: array<string, array{rules: list<array{message: string}>}>
 * }
 */
final readonly class PublicFormSchemas
{
    public const string DIRECTORY = 'var/storage/validations';

    /**
     * Constructs PublicFormSchemas
     */
    public function __construct(
        private string $directory = self::DIRECTORY,
        private Filesystem $filesystem = new Filesystem()
    ) {
    }

    /**
     * Reads a generated form without treating arbitrary route input as a path
     *
     * @return Schema|null
     */
    public function find(string $name): ?array
    {
        $file = $this->directory.'/'.$name.'.validations.json';
        if (preg_match('/\A[a-z][a-z0-9_]{0,63}\z/', $name) !== 1 || !$this->filesystem->exists($file)) {
            return null;
        }

        /** @var Schema $schema */
        $schema = json_decode($this->filesystem->readFile($file), true, flags: JSON_THROW_ON_ERROR);

        return $schema;
    }

    /**
     * Returns HTTP field feedback only when every failure matches a published message
     *
     * @param string $formName
     * @param array<string, string[]> $errors
     *
     * @return array<string, list<string>>
     */
    public function rejectedFields(string $formName, array $errors): array
    {
        $schema = $this->find($formName);
        $fields = [];
        foreach ($errors as $wire => $messages) {
            $rules = $schema['fields'][$wire]['rules'] ?? [];
            if (array_diff($messages, array_column($rules, 'message')) !== []) {
                return [];
            }

            $fields['body.'.$wire] = array_values($messages);
        }

        return $fields;
    }
}
