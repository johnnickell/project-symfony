<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Account;

use DateTimeImmutable;

/**
 * Class PermissionRecord
 *
 * Defines the XML-mapped storage fields independently of the released Permission aggregate.
 */
final class PermissionRecord
{
    public string $id;
    public string $name;
    public bool $managed;
    public string $tier;
    public DateTimeImmutable $createdAt;
    public DateTimeImmutable $updatedAt;
}
