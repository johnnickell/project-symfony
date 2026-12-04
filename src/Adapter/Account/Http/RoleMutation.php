<?php

declare(strict_types=1);

namespace App\Adapter\Account\Http;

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

    /**
     * Returns the exact permission for the mutation, not a catalog read permission
     */
    public function permission(): string
    {
        return match ($this) {
            self::CREATE              => 'CREATE_ROLES',
            self::RENAME              => 'UPDATE_ROLES',
            self::REMOVE              => 'DELETE_ROLES',
            self::GRANT, self::REVOKE => 'MANAGE_ROLE_PERMISSIONS'
        };
    }

    /**
     * Returns the verb shared by route matching and request admission
     */
    public function method(): string
    {
        return match ($this) {
            self::CREATE               => 'POST',
            self::RENAME               => 'PATCH',
            self::GRANT                => 'PUT',
            self::REMOVE, self::REVOKE => 'DELETE'
        };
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
