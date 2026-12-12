<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Account;

/**
 * Class RefreshDigestRecord
 *
 * Maps the current and spent credential lookup index.
 */
final class RefreshDigestRecord
{
    private string $digest;
    private string $sessionId;
}
