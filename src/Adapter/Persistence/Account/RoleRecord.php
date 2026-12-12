<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Account;

use DateTimeImmutable;

/**
 * Class RoleRecord
 *
 * Defines the XML-mapped storage fields independently of the released Role aggregate.
 */
final class RoleRecord
{
    private string $id;
    private string $name;
    private bool $managed;
    private DateTimeImmutable $createdAt;
    private DateTimeImmutable $updatedAt;
    private string $revision;
    /** @var list<string> */
    private array $permissionIds;
}
