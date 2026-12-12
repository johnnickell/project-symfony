<?php

declare(strict_types=1);

namespace App\Adapter\Http\Security\Account;

use Closure;
use Fight\AccessControl\Domain\AccessControl\Authorization\AuthenticatedUserPrincipal;
use Fight\AccessControl\Domain\AccessControl\Authorization\Exception\PrincipalResolutionException;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionName;
use Fight\Common\Application\Error\Exception\AuthenticationRequired;
use Fight\Common\Application\Error\Exception\InvalidInput;
use Fight\Common\Application\Error\Exception\PermissionDenied;

/**
 * Class ProtectedAccountAccess
 *
 * Requires live human authority and canonical route identities
 */
final readonly class ProtectedAccountAccess
{
    /**
     * Constructs ProtectedAccountAccess
     *
     * @phpstan-param Closure(): AuthenticatedUserPrincipal $principals
     */
    public function __construct(private Closure $principals)
    {
    }

    /**
     * Rejects route identity spellings outside the public UUID contract
     */
    public static function canonicalId(string $id): string
    {
        if (preg_match('/\A[a-f0-9]{8}-[a-f0-9]{4}-[1-8][a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}\z/', $id) !== 1) {
            throw new InvalidInput();
        }

        return $id;
    }

    /**
     * Checks exact permissions on the same current bearer principal
     */
    public function requirePermission(string $name, string ...$additional): AuthenticatedUserPrincipal
    {
        try {
            $principal = ($this->principals)();
        } catch (PrincipalResolutionException) {
            throw new AuthenticationRequired();
        }

        foreach ([$name, ...$additional] as $permission) {
            if (!$principal->hasPermission(PermissionName::fromString($permission))) {
                throw new PermissionDenied();
            }
        }

        return $principal;
    }
}
