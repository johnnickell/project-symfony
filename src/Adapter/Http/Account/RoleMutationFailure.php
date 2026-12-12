<?php

declare(strict_types=1);

namespace App\Adapter\Http\Account;

use Fight\AccessControl\Domain\AccessControl\Role\Exception\CustomRoleException;
use Fight\AccessControl\Domain\AccessControl\Role\Exception\RoleConflictException;
use Fight\AccessControl\Domain\AccessControl\Role\Exception\RoleNameException;
use Fight\AccessControl\Domain\AccessControl\Role\Exception\RoleRevisionException;
use Fight\Common\Application\Error\Exception\InvalidInput;
use Fight\Common\Application\Error\Exception\PreconditionFailed;
use Fight\Common\Application\Error\Exception\RuleViolation;
use Fight\Common\Application\Error\Exception\StateConflict;
use Throwable;

/**
 * Class RoleMutationFailure
 */
final class RoleMutationFailure
{
    /**
     * Normalizes Role conflicts for JSON revisions, not HTTP If-Match preconditions
     */
    public static function from(Throwable $failure): Throwable
    {
        return match (true) {
            $failure instanceof RoleNameException, $failure instanceof RoleRevisionException => new InvalidInput(),
            $failure instanceof CustomRoleException, $failure instanceof RuleViolation => new StateConflict(),
            $failure instanceof PreconditionFailed && $failure->getPrevious() instanceof RoleConflictException
                => new StateConflict(),
            default => $failure
        };
    }
}
