<?php

declare(strict_types=1);

use App\Adapter\Http\OpenApi\AccountWire;
use ProjectTooling\OpenApi\OpenApiOperation;
use ProjectTooling\OpenApi\OpenApiResponse;

$ref = static fn (string $name): array => ['$ref' => '#/components/schemas/'.$name];
$released = static fn (string $name): array => $ref('Fight.AccessControl.'.$name);
$enum = static fn (string ...$values): array => ['type' => 'string', 'enum' => $values];
$list = static fn (array $items): array => ['type' => 'array', 'items' => $items];
$object = static fn (array $fields, ?array $required = null): array => [
    'type' => 'object', 'additionalProperties' => false,
    ...($fields === [] ? [] : ['required' => $required ?? array_keys($fields), 'properties' => $fields])
];
$json = static fn (array $schema): array => ['application/json' => ['schema' => $schema]];
$true = ['type' => 'boolean', 'enum' => [true]];
$null = ['type' => 'null'];
$string = ['type' => 'string'];
$boolean = ['type' => 'boolean'];
$integer = ['type' => 'integer'];
$uuid = ['type' => 'string', 'format' => 'uuid'];
$time = ['type' => 'string', 'format' => 'date-time'];
$nullable = static fn (array $schema): array => ['oneOf' => [$schema, $null]];
$email = AccountWire::EMAIL;
$permissionName = $released('PermissionName');
$roleName = $released('RoleName');
$revision = $released('RoleRevision');
$formNames = ['login', 'invitation_activation', 'password_reset_request', 'password_reset_completion', 'password_change'];
$pageOf = static fn (string $name): array => $object([
    'page' => $integer, 'per_page' => $integer, 'total_pages' => $integer, 'total_records' => $integer,
    'records' => $list($ref($name))
]);
$delivery = $released('InvitationDeliveryStatus');
$schemas = [
    'Access' => $object(['access_token' => $string, 'issued_at' => $integer, 'expires_at' => $integer]),
    'Principal' => $object([
        'user_id' => $uuid, 'email' => $email, 'roles' => $list($roleName), 'permissions' => $list($permissionName)
    ]),
    'Csrf' => $object(['proof' => $string, 'expires_at' => $integer]),
    'Form' => $object([
        'schema_version' => ['type' => 'integer', 'enum' => [1]], 'form_name' => $enum(...$formNames),
        'revision' => ['type' => 'string', 'pattern' => '^[0-9a-f]{64}$'],
        'fields' => ['type' => 'object', 'additionalProperties' => $ref('FormField')]
    ]),
    'FormField' => $object([
        'client_field' => $string,
        'rules' => $list($object([
            'type' => $enum('Required', 'Type', 'MinLength', 'MaxLength', 'Same'),
            'args' => $list($string), 'message' => $string, 'depends_on' => $list($string)
        ]))
    ]),
    'User' => $object([
        'user_id' => $uuid, 'email' => $email, 'state' => $enum('pending_activation', 'active', 'disabled', 'deleted'),
        'roles' => $list($object(['name' => $roleName, 'managed' => $boolean])),
        'created_at' => $time, 'updated_at' => $time
    ]),
    'Role' => $object(['role_id' => $uuid, 'name' => $roleName, 'managed' => $boolean, 'revision' => $revision]),
    'RoleCreated' => $object(['role_id' => $uuid]),
    'Permission' => $object([
        'permission_id' => $uuid, 'name' => $permissionName,
        'tier' => $enum('ADMIN_SAFE', 'SUPER_ADMIN_ONLY'), 'managed' => $boolean
    ]),
    'Membership' => $object(['role_id' => $uuid, 'revision' => $revision, 'permissions' => $list($ref('Permission'))]),
    'Session' => $object([
        'session_id' => $uuid, 'browser_family' => $enum('Unknown'), 'device_class' => $enum('unknown'),
        'created_at' => $time, 'last_activity_at' => $time, 'idle_expires_at' => $time, 'absolute_expires_at' => $time,
        'remembered' => $boolean, 'current' => $boolean
    ]),
    'Invitation' => $nullable($delivery),
    'InvitationIssuance' => $object([
        'user_id' => $nullable($uuid), 'assignment' => $enum('unknown', 'unconfirmed', 'confirmed'),
        'audit' => $enum('unconfirmed', 'confirmed'), 'delivery' => $nullable($delivery)
    ]),
    'PasswordChangeValidationFail' => $object([
        'status' => $enum('fail'),
        'data' => $object(['fields' => $object([
            'body.current_password' => $list($string),
            'body.password' => $list($string)
        ], []) + ['minProperties' => 1]])
    ]),
    'Fail' => $object(['status' => $enum('fail'), 'data' => ['type' => 'object']]),
    'Error' => $object(['status' => $enum('error'), 'message' => $string, 'data' => ['type' => ['object', 'null']]], [
        'status', 'message'
    ])
];
foreach (['User', 'Role', 'Permission', 'Session'] as $record) {
    $schemas[$record.'Page'] = $pageOf($record);
}

$security = [
    'AccessBearer' => ['type' => 'http', 'scheme' => 'bearer'],
    'CsrfProof' => ['type' => 'apiKey', 'in' => 'header', 'name' => 'X-CSRF-Proof'],
    'NonceCookie' => ['type' => 'apiKey', 'in' => 'cookie', 'name' => '__Secure-symfony_account_csrf'],
    'RefreshCookie' => ['type' => 'apiKey', 'in' => 'cookie', 'name' => '__Secure-symfony_account_refresh']
];
$codes = [
    400 => 'Invalid fields, identifiers or query', 401 => 'Authentication required', 403 => 'Admission denied',
    404 => 'Resource not found', 409 => 'State conflict. Refetch and confirm again; never replay automatically.',
    422 => 'Rule violation', 429 => 'Too many requests',
    500 => 'Internal server error. A write may have committed: refetch before another operation.',
    503 => 'Temporarily unavailable or completion unconfirmed; reconcile before retrying.'
];
$header = static fn (string $description, array $schema): array => ['description' => $description, 'schema' => $schema];
$cookies = 'Host-only Secure, HttpOnly, SameSite=Strict cookies at /api/v1/auth.';
$describe = static function (OpenApiOperation $operation, OpenApiResponse $response) use (
    $codes, $json, $ref, $released, $object, $enum, $header, $string, $integer, $cookies
): array {
    $access = $operation->security;
    $data = match (true) {
        is_string($response->data) => $ref($response->data),
        is_array($response->data) => $object($response->data),
        default => null
    };
    $errors = $response->errors;
    $status = $response->status;
    $cache = ['Cache-Control' => $header('Always includes no-store.', $string)];
    $cookieHeader = ['Set-Cookie' => $header($cookies, $string)];
    $responses = [$status => [
        'description' => $status === 201 ? 'Created' : 'Success',
        'headers' => $cache + ($response->setsCookies ? $cookieHeader : []),
        'content' => $json($data === null ? $released('JSend.Success.Empty') : $object([
            'status' => $enum('success'), 'data' => $data
        ]))
    ]];
    sort($errors, SORT_NUMERIC);
    foreach ($errors as $code) {
        $headers = $cache + match ($code) {
            401 => ['WWW-Authenticate' => $header('Bearer challenge.', $enum('Bearer'))],
            429 => ['Retry-After' => $header('Delay in seconds when provided.', $integer)],
            default => []
        };
        if ($code === 401 && isset($access['RefreshCookie'])) {
            $headers += $cookieHeader;
        }
        $responses[$code] = [
            'description' => $codes[$code], 'headers' => $headers,
            'content' => $json($response->special[$code] ?? $ref($code < 500 ? 'Fail' : 'Error'))
        ];
    }

    return [
        'summary' => $operation->summary, 'security' => $access === [] ? [] : [$access], 'responses' => $responses,
        ...($operation->parameters === [] ? [] : ['parameters' => $operation->parameters]),
        ...($operation->body === null ? [] : ['requestBody' => [
            'required' => true,
            'content' => $json($object($operation->body, $operation->required))
        ]])
    ];
};

return [
    'describe' => $describe,
    'forms' => $formNames,
    'components' => ['schemas' => $schemas, 'securitySchemes' => $security]
];
