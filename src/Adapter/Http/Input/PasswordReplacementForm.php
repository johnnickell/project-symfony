<?php

declare(strict_types=1);

namespace App\Adapter\Http\Input;

/**
 * Class PasswordReplacementForm
 *
 * Shared field rules for forms that set a new password
 */
final class PasswordReplacementForm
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
            ...AccountForm::RULES['messages'],
            'min_length' => 'Enter at least %2$d characters.'
        ]
    ];
}
