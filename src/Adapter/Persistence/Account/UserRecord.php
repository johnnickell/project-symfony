<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Account;

use DateTimeImmutable;

/**
 * Class UserRecord
 *
 * Defines the XML-mapped storage fields independently of the released User aggregate.
 */
final class UserRecord
{
    private string $id;
    private string $email;
    private ?string $pendingEmail = null;
    private string $state;
    private ?string $passwordHash = null;
    private int $authenticationVersion;
    private int $authRevision;
    private int $canonicalRevision;
    private int $reservationRevision;
    private int $assignmentRevision;
    /** @var list<string> */
    private array $roleIds;
    private DateTimeImmutable $createdAt;
    private DateTimeImmutable $updatedAt;
}
