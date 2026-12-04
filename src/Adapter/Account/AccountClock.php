<?php

declare(strict_types=1);

namespace App\Adapter\Account;

use DateTimeImmutable;
use DateTimeZone;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;

/**
 * Class AccountClock
 *
 * Supplies the current UTC time to local account operations
 */
final class AccountClock implements Clock
{
    /**
     * @inheritDoc
     */
    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }
}
