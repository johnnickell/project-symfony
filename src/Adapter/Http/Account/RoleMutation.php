<?php

declare(strict_types=1);

namespace App\Adapter\Http\Account;

/**
 * Enum RoleMutation
 *
 * Names the independently admitted Role operations.
 */
enum RoleMutation: string
{
    case CREATE = 'create';
    case RENAME = 'rename';
    case REMOVE = 'remove';
    case GRANT  = 'grant';
    case REVOKE = 'revoke';

    public const array ADMISSION = [
        'create' => ['permission' => 'CREATE_ROLES', 'method' => 'POST'],
        'rename' => ['permission' => 'UPDATE_ROLES', 'method' => 'PATCH'],
        'remove' => ['permission' => 'DELETE_ROLES', 'method' => 'DELETE'],
        'grant'  => ['permission' => 'MANAGE_ROLE_PERMISSIONS', 'method' => 'PUT'],
        'revoke' => ['permission' => 'MANAGE_ROLE_PERMISSIONS', 'method' => 'DELETE']
    ];

    /**
     * Returns the exact permission for the mutation, not a catalog read permission
     */
    public function permission(): string
    {
        return self::ADMISSION[$this->value]['permission'];
    }

    /**
     * Returns the verb shared by route matching and request admission
     */
    public function method(): string
    {
        return self::ADMISSION[$this->value]['method'];
    }

    /**
     * Returns the closed set of required input fields
     *
     * @return list<string>
     */
    public function fields(): array
    {
        return match ($this) {
            self::CREATE              => ['name'],
            self::RENAME              => ['name', 'expected_revision'],
            self::REMOVE              => ['expected_revision', 'confirm'],
            self::GRANT, self::REVOKE => ['confirm']
        };
    }
}
