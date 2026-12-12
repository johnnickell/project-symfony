<?php

declare(strict_types=1);

namespace App\Adapter\Account\Credential;

use Fight\AccessControl\Application\AccessControl\ActivationGrant\Service\ActivationCredentialGenerator;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationCredential;

/**
 * Class RandomActivationCredentialGenerator
 *
 * Generates an opaque activation credential from operating-system randomness
 */
final class RandomActivationCredentialGenerator implements ActivationCredentialGenerator
{
    /**
     * @inheritDoc
     */
    public function generate(): ActivationCredential
    {
        return ActivationCredential::fromString(bin2hex(random_bytes(32)));
    }
}
