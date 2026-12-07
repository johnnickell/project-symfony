<?php

declare(strict_types=1);

namespace App\Adapter\Account\Persistence;

use DateTimeImmutable;

/**
 * Class RoleRecord
 *
 * Defines the XML-mapped storage fields independently of the released Role aggregate.
 */
final class RoleRecord
{
    public string $id;
    public string $name;
    public bool $managed;
    public DateTimeImmutable $createdAt;
    public DateTimeImmutable $updatedAt;
    public string $revision;
    /** @var list<string> */
    public array $permissionIds;
}
