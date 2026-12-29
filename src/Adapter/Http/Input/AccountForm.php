<?php

declare(strict_types=1);

namespace App\Adapter\Http\Input;

/**
 * Class AccountForm
 *
 * Limits and field messages shared across account forms
 */
final class AccountForm
{
    public const array RULES = [
        'names'    => [
            'login'      => 'login',
            'activation' => 'invitation_activation',
            'request'    => 'password_reset_request',
            'completion' => 'password_reset_completion',
            'change'     => 'password_change'
        ],
        'max'      => [
            'email'    => 254,
            'password' => 128,
            'activate' => 512,
            'reset'    => 4096
        ],
        'messages' => [
            'required'   => 'Enter your %s.',
            'type'       => 'Enter text.',
            'min_length' => 'Enter your %s.',
            'max_length' => 'Enter no more than %2$d characters.'
        ]
    ];
}
