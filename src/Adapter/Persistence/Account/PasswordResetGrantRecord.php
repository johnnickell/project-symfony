<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Account;

/**
 * Class PasswordResetGrantRecord
 */
final class PasswordResetGrantRecord extends GrantRecord
{
    public int $authenticationVersion;
    public int $canonicalRevision;
}
