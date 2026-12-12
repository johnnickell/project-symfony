<?php

declare(strict_types=1);

namespace App\Adapter\Http\Security\Account;

use Fight\AccessControl\Application\AccessControl\Authorization\Service\AuthenticationContext;
use Fight\AccessControl\Domain\AccessControl\Authorization\AuthenticatedUserPrincipal;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Class AccountIdentity
 *
 * Adapts one live human principal to the stateless Symfony firewall
 */
final readonly class AccountIdentity implements UserInterface
{
    /**
     * Constructs AccountIdentity
     */
    public function __construct(public AuthenticatedUserPrincipal $principal)
    {
    }

    /**
     * Returns verified identities and version for authoritative rechecks
     */
    public function getAuthenticationContext(): AuthenticationContext
    {
        return new AuthenticationContext(
            $this->principal->getUserId(),
            $this->principal->getRefreshSessionId(),
            $this->principal->getAuthenticationVersion()
        );
    }

    /**
     * @inheritDoc
     */
    public function getUserIdentifier(): string
    {
        return $this->principal->getUserId()->toString();
    }

    /**
     * Uses package permissions instead of Symfony role strings
     *
     * @return list<string>
     */
    public function getRoles(): array
    {
        return [];
    }
}
