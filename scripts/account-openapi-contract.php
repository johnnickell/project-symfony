<?php

declare(strict_types=1);

use App\Adapter\Account\Http\AccountAuthInput;
use App\Adapter\Account\Http\NewPasswordPolicy;
use App\Adapter\Account\Http\RoleMutation;
use App\Adapter\Account\Http\UserLifecycleOperation;

$ref = static fn (string $name): array => ['$ref' => '#/components/schemas/'.$name];
$released = static fn (string $name): array => $ref('Fight.AccessControl.'.$name);
$text = static fn (int $min, int $max): array => ['type' => 'string', 'minLength' => $min, 'maxLength' => $max];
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
$email = $text(1, AccountAuthInput::LIMITS['email']) + ['format' => 'email'];
$existing = $text(1, AccountAuthInput::LIMITS['existing_password']) + ['writeOnly' => true];
$new = $text(NewPasswordPolicy::RULES['min'], NewPasswordPolicy::RULES['max']) + ['writeOnly' => true];
$replacement = ['password' => $new, 'password_confirmation' => $new];
$redemption = static fn (string $limit): array => $object([
    'user_id' => $uuid, 'credential' => $text(1, AccountAuthInput::LIMITS[$limit]) + ['writeOnly' => true],
    ...$replacement
]);
$confirm = $object(['confirm' => $true]);
$permissionName = $released('PermissionName');
$roleName = $released('RoleName');
$revision = $released('RoleRevision');
$formNames = ['login', 'invitation_activation', 'password_reset_request', 'password_reset_completion', 'password_change'];
$query = static fn (string $name, array $schema): array => ['name' => $name, 'in' => 'query', 'schema' => $schema];
$page = [
    $query('page', ['type' => 'integer', 'minimum' => 1, 'maximum' => 1000, 'default' => 1]),
    $query('per_page', ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 25])
];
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
$nonce = ['NonceCookie' => [], 'CsrfProof' => []];
$bearer = ['AccessBearer' => []];
$codes = [
    400 => 'Invalid fields, identifiers or query', 401 => 'Authentication required', 403 => 'Admission denied',
    404 => 'Resource not found', 409 => 'State conflict. Refetch and confirm again; never replay automatically.',
    422 => 'Rule violation', 429 => 'Too many requests',
    500 => 'Internal server error. A write may have committed: refetch before another operation.',
    503 => 'Temporarily unavailable or completion unconfirmed; reconcile before retrying.'
];
$header = static fn (string $description, array $schema): array => ['description' => $description, 'schema' => $schema];
$cookies = 'Host-only Secure, HttpOnly, SameSite=Strict cookies at /api/v1/auth.';
$op = static function (
    string $summary, array $access, array $data, array $errors, ?array $body = null, array $parameters = [],
    int $status = 200, bool $setsCookies = false, array $special = []
) use ($codes, $json, $ref, $released, $object, $enum, $null, $header, $string, $integer, $cookies): array {
    $cache = ['Cache-Control' => $header('Always includes no-store.', $string)];
    $cookieHeader = ['Set-Cookie' => $header($cookies, $string)];
    $responses = [$status => [
        'description' => $status === 201 ? 'Created' : 'Success',
        'headers' => $cache + ($setsCookies ? $cookieHeader : []),
        'content' => $json($data === $null ? $released('JSend.Success.Empty') : $object([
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
            'content' => $json($special[$code] ?? $ref($code < 500 ? 'Fail' : 'Error'))
        ];
    }

    return [
        'summary' => $summary, 'security' => $access === [] ? [] : [$access], 'responses' => $responses,
        ...($parameters === [] ? [] : ['parameters' => $parameters]),
        ...($body === null ? [] : ['requestBody' => ['required' => true, 'content' => $json($body)]])
    ];
};
$protected = [400, 401, 403, 500];
$target = [...$protected, 404];
$mutate = [...$protected, 409];
$cookieAttempt = [400, 403, 429, 500];
$refresh = $nonce + ['RefreshCookie' => []];
$operations = [
    'account_csrf' => $op('Get a short-lived nonce-bound proof; not authentication.', [], $ref('Csrf'), [400, 403, 500], setsCookies: true),
    'account_form_schema' => $op('Read only allowlisted form shape metadata.', [], $ref('Form'), [400, 403, 404, 500]),
    'account_me' => $op('Read the live human identity and current authority.', $bearer, $ref('Principal'), $protected),
    'account_login' => $op('Sign in with a canonical email and password.', $nonce, $ref('Access'), [...$cookieAttempt, 401],
        $object(['email' => $email, 'password' => $existing, 'remember' => $boolean]), setsCookies: true),
    'account_activate' => $op('Redeem an invitation once and open a session.', $nonce, $ref('Access'),
        [...$cookieAttempt, 409, 422], $redemption('activation_credential'), setsCookies: true),
    'account_refresh' => $op('Rotate the current browser session once; do not retry conflicts.', $refresh, $ref('Access'),
        [...$cookieAttempt, 401, 409], $object([]), setsCookies: true),
    'account_logout' => $op('Clear cookies and sign out the session if a refresh cookie is present.', $nonce, $null,
        [...$cookieAttempt, 409], $object([]), setsCookies: true),
    'account_password_reset' => $op('Acknowledge a reset request without identifying accounts.', $nonce,
        $object(['accepted' => $true]), $cookieAttempt, $object(['email' => $email])),
    'account_password_reset_complete' => $op('Redeem a reset once and revoke sessions.', $nonce,
        $object(['completed' => $true]), [...$cookieAttempt, 409, 422], $redemption('reset_credential'), setsCookies: true),
    'account_password_change' => $op('Change the current password and revoke sessions.', $bearer,
        $object(['changed' => $true]), [...$mutate, 422, 429], $object(['current_password' => $existing, ...$replacement]), setsCookies: true),
    'account_own_sessions' => $op('List own sessions (READ_OWN_SESSIONS).', $bearer, $ref('SessionPage'), $protected, parameters: $page),
    'account_other_sessions' => $op('List sessions for an eligible other user (READ_SESSIONS).', $bearer,
        $ref('SessionPage'), $protected, parameters: $page),
    'account_revoke_own_session' => $op('Revoke another own session (DELETE_OWN_SESSIONS); use Logout for the current session.',
        $bearer, $null, $mutate, $object([])),
    'account_revoke_other_session' => $op('Revoke an eligible other user session (DELETE_SESSIONS) and audit the explanation privately.',
        $bearer, $null, $mutate, $object(['reason' => $text(1, 500)])),
    'account_invitation_issue' => $op('Issue once (INVITE_USERS); super_admin also needs ASSIGN_SUPER_ADMIN and explicit confirmation.',
        $bearer, $ref('InvitationIssuance'), [...$mutate, 422, 429, 503],
        $object(['email' => $email, 'mode' => $enum('ordinary', 'super_admin'), 'confirm_super_admin' => $boolean], ['email', 'mode']),
        status: 201, special: [503 => $object(['status' => $enum('error'), 'message' => $string, 'data' => $ref('InvitationIssuance')])]),
    'account_invitation_status' => $op('Read current invitation delivery status (READ_USERS), not receipt.',
        $bearer, $ref('Invitation'), $target),
    'account_role_membership' => $op('Read actual assigned permissions (READ_ROLES and READ_PERMISSIONS).',
        $bearer, $ref('Membership'), $target)
];
foreach (['retry', 'resend', 'email'] as $operation) {
    $operations['account_invitation_'.$operation] = $op(
        match ($operation) {
            'retry' => 'Retry eligible persisted delivery (MANAGE_USER_INVITATIONS).',
            'resend' => 'Queue a replacement delivery generation (MANAGE_USER_INVITATIONS).',
            'email' => 'Correct a pending invitation address (MANAGE_USER_INVITATIONS).'
        },
        $bearer, $null, [...$mutate, 429, 503], $operation === 'email' ? $object(['email' => $email]) : null
    );
}
foreach (['users' => 'User', 'roles' => 'Role', 'permissions' => 'Permission'] as $catalog => $record) {
    $right = 'READ_'.strtoupper($catalog);
    $sort = $catalog === 'users' ? $enum('ID', 'Created') : $enum('ID', 'Created', 'Name');
    $operations['account_list_'.$catalog] = $op('List '.$catalog.' ('.$right.') with stable ID ties; no search.',
        $bearer, $ref($record.'Page'), $protected, parameters: [
            ...$page, $query('sort', $sort + ['default' => 'Created']), $query('order', $enum('asc', 'desc') + ['default' => 'asc'])
        ]);
    $operations['account_read_'.$catalog] = $op('Read one '.$record.' ('.$right.').', $bearer, $ref($record), $target);
}
foreach (UserLifecycleOperation::cases() as $operation) {
    $operations['account_user_'.$operation->value] = $op(ucfirst($operation->value).' an eligible user ('.$operation->permission().').',
        $bearer, $null, [...$mutate, 404], $operation === UserLifecycleOperation::RESTORE
            ? $object(['confirm' => $true, 'restoration_state' => $enum('active', 'pending_activation')]) : $confirm);
}
$operations['account_user_role_put'] = $op('Assign a role (MANAGE_USER_ROLES); elevation needs ASSIGN_SUPER_ADMIN and confirmation.',
    $bearer, $null, [...$mutate, 404], $object(['confirm' => $true, 'confirm_super_admin' => $boolean], ['confirm']));
$operations['account_user_role_delete'] = $op('Remove an eligible assignment (MANAGE_USER_ROLES); managed Super Admin removal is unavailable.',
    $bearer, $null, [...$mutate, 404], $confirm);
$conflict = $object(['status' => $enum('fail'), 'data' => $object(['message' => $enum('State conflict.')])]);
foreach (RoleMutation::cases() as $operation) {
    $fields = array_intersect_key([
        'name' => ['allOf' => [$roleName], 'minLength' => 6, 'maxLength' => 255],
        'expected_revision' => $revision,
        'confirm' => $true
    ], array_flip($operation->fields()));
    $create = $operation === RoleMutation::CREATE;
    $operations['account_role_'.$operation->value] = $op(
        match ($operation) {
            RoleMutation::CREATE => 'Create a custom role (CREATE_ROLES).',
            RoleMutation::RENAME => 'Rename a custom role at its displayed revision (UPDATE_ROLES).',
            RoleMutation::REMOVE => 'Remove an unassigned custom role at its displayed revision (DELETE_ROLES).',
            RoleMutation::GRANT => 'Grant one eligible permission (MANAGE_ROLE_PERMISSIONS).',
            RoleMutation::REVOKE => 'Revoke one eligible permission (MANAGE_ROLE_PERMISSIONS).'
        },
        $bearer, $create ? $ref('RoleCreated') : ($operation === RoleMutation::RENAME ? $ref('Role') : $null),
        $create ? $mutate : [...$mutate, 404], $object($fields), status: $create ? 201 : 200, special: [409 => $conflict]
    );
}

return ['operations' => $operations, 'forms' => $formNames, 'components' => ['schemas' => $schemas, 'securitySchemes' => $security]];
