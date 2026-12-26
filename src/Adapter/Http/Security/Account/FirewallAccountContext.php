<?php

declare(strict_types=1);

namespace App\Adapter\Http\Security\Account;

use Fight\AccessControl\Domain\AccessControl\Authorization\AuthenticatedUserPrincipal;
use Fight\Common\Application\Error\Exception\AuthenticationRequired;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Class FirewallAccountContext
 *
 * Reads the firewall's identity without re-reading bearer credentials
 */
final readonly class FirewallAccountContext
{
    /**
     * Constructs FirewallAccountContext
     */
    public function __construct(private TokenStorageInterface $tokens)
    {
    }

    /**
     * Returns the principal resolved by the firewall for this request
     */
    public function principal(): AuthenticatedUserPrincipal
    {
        $user = $this->tokens->getToken()?->getUser();
        if (!$user instanceof AccountIdentity) {
            throw new AuthenticationRequired();
        }

        return $user->principal;
    }
}
