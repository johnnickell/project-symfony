<?php

declare(strict_types=1);

namespace App\Adapter\Http\Security\Account;

use Fight\AccessControl\Application\AccessControl\Authorization\Service\AuthenticationContext;
use Fight\AccessControl\Application\AccessControl\Authorization\Service\AuthenticationContextProvider;
use Fight\AccessControl\Domain\AccessControl\Authorization\AuthenticatedUserPrincipal;
use Fight\Common\Application\Error\Exception\AuthenticationRequired;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Class FirewallAccountContext
 *
 * Reads the firewall's identity without re-reading bearer credentials
 */
final readonly class FirewallAccountContext implements AuthenticationContextProvider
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
        return $this->identity()->principal;
    }

    /**
     * Returns verified claims for existing checks that require a fresh resolution
     */
    public function getAuthenticationContext(): AuthenticationContext
    {
        return $this->identity()->getAuthenticationContext();
    }

    /**
     * Requires a human authenticated by this firewall
     */
    private function identity(): AccountIdentity
    {
        $user = $this->tokens->getToken()?->getUser();
        if (!$user instanceof AccountIdentity) {
            throw new AuthenticationRequired();
        }

        return $user;
    }
}
