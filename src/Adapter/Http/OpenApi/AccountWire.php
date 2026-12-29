<?php

declare(strict_types=1);

namespace App\Adapter\Http\OpenApi;

use App\Adapter\Http\Input\AccountForm;
use App\Adapter\Http\Input\PasswordReplacementForm;

/**
 * Class AccountWire
 *
 * Reuses the account API's shared permission-independent wire shapes.
 */
final class AccountWire
{
    public const array BEARER = ['AccessBearer' => []];
    public const array NONCE = ['NonceCookie' => [], 'CsrfProof' => []];
    public const array REFRESH = [...self::NONCE, 'RefreshCookie' => []];
    public const array PROTECTED = [400, 401, 403, 500];
    public const array TARGET = [...self::PROTECTED, 404];
    public const array MUTATE = [...self::PROTECTED, 409];
    public const array COOKIE_ATTEMPT = [400, 403, 429, 500];
    public const array EMAIL = [
        'type' => 'string', 'minLength' => 1, 'maxLength' => AccountForm::RULES['max']['email'], 'format' => 'email'
    ];
    public const array CURRENT_PASSWORD = [
        'type'      => 'string',
        'minLength' => 1,
        'maxLength' => AccountForm::RULES['max']['password'],
        'writeOnly' => true
    ];
    public const array NEW_PASSWORD = [
        'type'      => 'string',
        'minLength' => PasswordReplacementForm::RULES['min'],
        'maxLength' => PasswordReplacementForm::RULES['max'],
        'writeOnly' => true
    ];
    public const array ACTIVATION_CREDENTIAL = [
        'type'      => 'string',
        'minLength' => 1,
        'maxLength' => AccountForm::RULES['max']['activate'],
        'writeOnly' => true
    ];
    public const array RESET_CREDENTIAL = [
        'type'      => 'string',
        'minLength' => 1,
        'maxLength' => AccountForm::RULES['max']['reset'],
        'writeOnly' => true
    ];
    public const array CONFIRMED = ['type' => 'boolean', 'enum' => [true]];
    public const array ROLE_REVISION = ['$ref' => '#/components/schemas/Fight.AccessControl.RoleRevision'];
    public const array UUID = ['type' => 'string', 'format' => 'uuid'];
    public const array PAGE = [
        ['name' => 'page', 'in' => 'query', 'schema' => [
            'type' => 'integer', 'minimum' => 1, 'maximum' => 1000, 'default' => 1
        ]],
        ['name' => 'per_page', 'in' => 'query', 'schema' => [
            'type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 25
        ]]
    ];
    public const array ORDER = [
        'name'   => 'order',
        'in'     => 'query',
        'schema' => ['type' => 'string', 'enum' => ['asc', 'desc'], 'default' => 'asc']
    ];
    public const array ROLE_CONFLICT = [
        'type' => 'object', 'additionalProperties' => false, 'required' => ['status', 'data'], 'properties' => [
            'status' => ['type' => 'string', 'enum' => ['fail']],
            'data'   => [
                'type'                 => 'object',
                'additionalProperties' => false,
                'required'             => ['message'],
                'properties'           => ['message' => ['type' => 'string', 'enum' => ['State conflict.']]]
            ]
        ]
    ];
}
