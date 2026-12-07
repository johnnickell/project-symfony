<?php

declare(strict_types=1);

namespace App\Adapter\Account\Persistence;

use DateTimeImmutable;

/**
 * Class UserRecord
 *
 * Defines the XML-mapped storage fields independently of the released User aggregate.
 */
final class UserRecord
{
    public string $id;
    public string $email;
    public ?string $pendingEmail = null;
    public string $state;
    public ?string $passwordHash = null;
    public int $authenticationVersion;
    public int $authRevision;
    public int $canonicalRevision;
    public int $reservationRevision;
    public int $assignmentRevision;
    /** @var list<string> */
    public array $roleIds;
    public DateTimeImmutable $createdAt;
    public DateTimeImmutable $updatedAt;
}
