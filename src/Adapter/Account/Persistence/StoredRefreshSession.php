<?php

declare(strict_types=1);

namespace App\Adapter\Account\Persistence;

use DateTimeImmutable;
use DateTimeZone;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSession;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionId;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use LogicException;

/**
 * Class StoredRefreshSession
 *
 * Uses the released persistence constructor to restore session authority without plaintext credentials.
 *
 * @phpstan-type SessionRow array{
 *     id: string, user_id: string, credential_digest: string, used_digests: string, created_at: string,
 *     last_activity_at: string, idle_expires_at: string, absolute_expires_at: string,
 *     authentication_version: int|numeric-string, remembered: int|numeric-string,
 *     revision: int|numeric-string, revoked: int|numeric-string, total?: int|numeric-string
 * }
 */
final class StoredRefreshSession extends RefreshSession
{
    /**
     * Restores a session from its stored authority and exact UTC timestamps
     *
     * @phpstan-param SessionRow $row
     */
    public static function fromRow(array $row): self
    {
        $history = self::history($row['used_digests']);
        $utc = new DateTimeZone('UTC');
        $activity = new DateTimeImmutable($row['last_activity_at'], $utc);

        return new self(
            RefreshSessionId::fromString($row['id']),
            UserId::fromString($row['user_id']),
            $row['credential_digest'],
            $history,
            new DateTimeImmutable($row['created_at'], $utc),
            $activity,
            $history === [] ? null : $activity,
            new DateTimeImmutable($row['idle_expires_at'], $utc),
            new DateTimeImmutable($row['absolute_expires_at'], $utc),
            (int) $row['authentication_version'],
            (bool) $row['remembered'],
            (int) $row['revision'],
            (bool) $row['revoked']
        );
    }

    /**
     * Retrieves the ordered digest history from JSON, failing closed on impossible stored types
     *
     * @phpstan-return list<string>
     */
    public static function history(string $json): array
    {
        $history = json_decode($json, flags: JSON_THROW_ON_ERROR);
        if (
            !is_array($history)
            || !array_is_list($history)
            || !array_all($history, static fn(mixed $digest): bool => is_string($digest))
        ) {
            throw new LogicException('Stored refresh session history is invalid.');
        }

        return $history;
    }
}
