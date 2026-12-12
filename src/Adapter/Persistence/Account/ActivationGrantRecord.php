<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Account;

/**
 * Class ActivationGrantRecord
 */
final class ActivationGrantRecord extends GrantRecord
{
    public string $origin;
}
