<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Account;

/**
 * Class RefreshSessionRecord
 *
 * Maps storage for scalar reads and immediate DQL updates under the account fence.
 */
final class RefreshSessionRecord
{
    public string $id;
    public string $userId;
    public string $credentialDigest;
    public string $createdAt;
    public string $lastActivityAt;
    public string $idleExpiresAt;
    public string $absoluteExpiresAt;
    public int $authenticationVersion;
    public int $remembered;
    public int $revision;
    public int $revoked;
    public string $usedDigests;
}
