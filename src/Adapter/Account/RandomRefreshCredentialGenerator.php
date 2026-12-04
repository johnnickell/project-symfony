<?php

declare(strict_types=1);

namespace App\Adapter\Account;

use Fight\AccessControl\Application\AccessControl\RefreshSession\Service\RefreshCredentialGenerator;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshCredential;

/**
 * Class RandomRefreshCredentialGenerator
 *
 * Generates unpredictable opaque browser refresh credentials
 */
final class RandomRefreshCredentialGenerator implements RefreshCredentialGenerator
{
    /**
     * @inheritDoc
     */
    public function generate(): RefreshCredential
    {
        return RefreshCredential::fromString(bin2hex(random_bytes(32)));
    }
}
