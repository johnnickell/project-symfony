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
    private string $id;
    private string $userId;
    private string $credentialDigest;
    private string $createdAt;
    private string $lastActivityAt;
    private string $idleExpiresAt;
    private string $absoluteExpiresAt;
    private int $authenticationVersion;
    private int $remembered;
    private int $revision;
    private int $revoked;
    private string $usedDigests;
}
