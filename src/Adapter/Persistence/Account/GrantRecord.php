<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Account;

/**
 * Class GrantRecord
 *
 * Maps common columns of the existing activation and reset histories.
 */
abstract class GrantRecord
{
    public int $generation;
    public string $id;
    public string $userId;
    public string $deliveryId;
    public string $credentialHash;
    public int $revision;
    public string $email;
    public string $expiresAt;
    public ?string $consumedAt = null;
    public ?string $revokedAt = null;
    public ?string $ciphertext = null;
    public string $dueAt;
    public string $status;
    public ?string $claimToken = null;
    public ?string $claimedAt = null;
    public ?string $leaseUntil = null;
    public int $attemptCount;
    public ?string $lastAttemptAt = null;
    public ?string $lastOutcomeAt = null;
    public ?string $lastFailure = null;
}
