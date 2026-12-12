<?php

declare(strict_types=1);

namespace App\Adapter\Http\Input\Account;

use Fight\AccessControl\Domain\AccessControl\Role\RoleName;
use Fight\Common\Application\Error\Exception\InvalidInput;

/**
 * Class CustomRoleInput
 */
final class CustomRoleInput
{
    /**
     * Bounds input before passing it to the package's canonical name parser
     */
    public static function name(mixed $value): RoleName
    {
        if (!is_string($value) || strlen($value) > 255) {
            throw new InvalidInput();
        }

        return RoleName::fromString($value);
    }
}
