<?php

declare(strict_types=1);

namespace App\Adapter\Http\Input\Account;

use Fight\Common\Application\Error\Exception\ServiceUnavailable;
use SensitiveParameter;

/**
 * Class NewPasswordPolicy
 *
 * Applies the local password-setting contract without modifying the accepted bytes
 */
final readonly class NewPasswordPolicy
{
    public const array RULES = [
        'min'      => self::FORM['min'],
        'max'      => self::FORM['max'],
        'guidance' => <<<'GUIDANCE'
        Use 8–128 characters: uppercase, lowercase, number and symbol. Known-common passwords cannot be used.
        GUIDANCE,
        'fields'   => [
            [
                'field'  => 'password',
                'label'  => 'password',
                'rules'  => 'required|type[string]|min_length['.self::FORM['min'].']|max_length['.self::FORM['max'].']',
                'errors' => self::FORM['errors']
            ],
            [
                'field'  => 'password_confirmation',
                'label'  => 'passwordConfirmation',
                'rules'  => 'required|type[string]|min_length['.self::FORM['min'].']|max_length['.self::FORM['max'].']',
                'errors' => self::FORM['errors']
            ],
            [
                'field'  => 'password_confirmation',
                'label'  => 'passwordConfirmation',
                'rules'  => 'same[password]',
                'errors' => ['same' => 'The passwords must match.']
            ]
        ]
    ];

    private const array FORM = [
        'min'    => 8,
        'max'    => 128,
        'errors' => [
            ...FormValidationFailed::TEXT_ERRORS,
            'min_length' => 'Enter at least %2$d characters.'
        ]
    ];

    /**
     * Constructs NewPasswordPolicy
     */
    public function __construct(#[SensitiveParameter] private string $corpus, string $checksum)
    {
        if (!hash_equals($checksum, hash('sha256', $this->corpus))) {
            throw new ServiceUnavailable();
        }
    }

    /**
     * Rejects unsuitable or known-common new passwords
     */
    public function requireAccepted(#[SensitiveParameter] string $candidate): void
    {
        if (
            !mb_check_encoding($candidate, 'UTF-8') || mb_strlen($candidate, 'UTF-8') < self::RULES['min']
            || mb_strlen($candidate, 'UTF-8') > self::RULES['max']
            || preg_match('/\p{Lu}/u', $candidate) !== 1 || preg_match('/\p{Ll}/u', $candidate) !== 1
            || preg_match('/\p{N}/u', $candidate) !== 1 || preg_match('/[\p{P}\p{S}]/u', $candidate) !== 1
        ) {
            throw new NewPasswordRejected();
        }

        // Fold ASCII case for the corpus lookup only; scan every digest before reporting a match.
        $digest = hash('sha256', strtolower($candidate));
        $found = 0;
        $length = strlen($this->corpus);
        for ($offset = 0; $offset < $length; $offset += 65) {
            $found |= (int) hash_equals($digest, substr($this->corpus, $offset, 64));
        }

        if ($found !== 0) {
            throw new NewPasswordRejected();
        }
    }
}
