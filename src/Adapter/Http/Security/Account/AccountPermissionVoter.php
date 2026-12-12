<?php

declare(strict_types=1);

namespace App\Adapter\Http\Security\Account;

use Fight\AccessControl\Domain\AccessControl\Permission\Exception\PermissionNameException;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionName;
use Psr\Log\LoggerInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Class AccountPermissionVoter
 *
 * Grants only exact permissions on the live human identity
 *
 * @extends Voter<string, mixed>
 */
final class AccountPermissionVoter extends Voter
{
    private const string PREFIX = 'PERMISSION_TO:';

    /**
     * Constructs AccountPermissionVoter
     */
    public function __construct(private readonly LoggerInterface $logger)
    {
    }

    /**
     * @inheritDoc
     */
    protected function supports(string $attribute, mixed $subject): bool
    {
        return str_starts_with($attribute, self::PREFIX);
    }

    /**
     * @inheritDoc
     */
    protected function voteOnAttribute(
        string $attribute,
        mixed $subject,
        TokenInterface $token,
        ?Vote $vote = null
    ): bool {
        try {
            $permission = PermissionName::fromString(substr($attribute, strlen(self::PREFIX)));
        } catch (PermissionNameException) {
            $this->logger->warning('Invalid PERMISSION_TO declaration on an account Action.');

            return false;
        }

        $user = $token->getUser();

        return $user instanceof AccountIdentity && $user->principal->hasPermission($permission);
    }
}
