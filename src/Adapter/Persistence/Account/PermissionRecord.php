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
    private string $id;
    private string $name;
    private bool $managed;
    private string $tier;
    private DateTimeImmutable $createdAt;
    private DateTimeImmutable $updatedAt;
}
