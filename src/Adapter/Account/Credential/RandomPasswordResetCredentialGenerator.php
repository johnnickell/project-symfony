<?php

declare(strict_types=1);

namespace App\Adapter\Account\Credential;

use Fight\AccessControl\Application\AccessControl\PasswordResetGrant\Service\PasswordResetCredentialGenerator;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\PasswordResetCredential;

/**
 * Class RandomPasswordResetCredentialGenerator
 *
 * Generates an opaque password reset credential from operating-system randomness
 */
final class RandomPasswordResetCredentialGenerator implements PasswordResetCredentialGenerator
{
    /**
     * @inheritDoc
     */
    public function generate(): PasswordResetCredential
    {
        return PasswordResetCredential::fromString(bin2hex(random_bytes(32)));
    }
}
