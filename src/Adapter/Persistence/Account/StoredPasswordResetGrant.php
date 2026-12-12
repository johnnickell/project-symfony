<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Account;

use DateTimeImmutable;
use DateTimeZone;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\PasswordResetGrant;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\PasswordResetGrantId;
use Fight\AccessControl\Domain\AccessControl\User\RecoveryAuthority;
use SensitiveParameter;

/**
 * Class StoredPasswordResetGrant
 *
 * Maps complete reset generations without retaining plaintext credentials.
 *
 * @phpstan-import-type DeliveryRow from StoredPasswordResetDelivery
 * @phpstan-type GrantRow DeliveryRow&array{
 *     id: string, credential_hash: string, authentication_version: int|numeric-string,
 *     canonical_revision: int|numeric-string, consumed_at: ?string, revoked_at: ?string,
 *     revision: int|numeric-string, ...
 * }
 */
final class StoredPasswordResetGrant extends PasswordResetGrant
{
    /**
     * Restores a generation with both persisted authority counters
     *
     * @phpstan-param GrantRow $row
     */
    public static function fromRow(#[SensitiveParameter] array $row): self
    {
        $utc = new DateTimeZone('UTC');
        $delivery = StoredPasswordResetDelivery::fromRow($row);

        return new self(
            PasswordResetGrantId::fromString($row['id']),
            $delivery->getUserId(),
            $row['credential_hash'],
            $delivery->getExpiresAt(),
            $delivery,
            new RecoveryAuthority((int) $row['authentication_version'], (int) $row['canonical_revision']),
            $row['consumed_at'] === null ? null : new DateTimeImmutable($row['consumed_at'], $utc),
            $row['revoked_at'] === null ? null : new DateTimeImmutable($row['revoked_at'], $utc),
            (int) $row['revision']
        );
    }

    /**
     * Maps all state for persistence and exact predecessor comparison
     *
     * @return array<string, int|string|null>
     */
    public static function state(PasswordResetGrant $grant): array
    {
        $delivery = $grant->getDelivery();

        return [
            'id'                     => $grant->getId()->toString(),
            'user_id'                => $grant->getUserId()->toString(),
            'delivery_id'            => $delivery->getId()->toString(),
            'credential_hash'        => $grant->getCredentialHash(),
            'authentication_version' => $grant->getAuthority()->getAuthenticationVersion(),
            'canonical_revision'     => $grant->getAuthority()->getCanonicalEmailRevision(),
            'revision'               => $grant->getRevision(),
            'email'                  => $delivery->getEmail()->canonical(),
            'expires_at'             => self::stamp($grant->getExpiresAt()),
            'consumed_at'            => self::optionalStamp($grant->getConsumedAt()),
            'revoked_at'             => self::optionalStamp($grant->getRevokedAt()),
            'ciphertext'             => $delivery->getEncryptedMaterial()?->reveal(),
            'due_at'                 => self::stamp($delivery->getDueAt()),
            'status'                 => $delivery->getStatus()->value,
            'claim_token'            => $delivery->getClaimToken()?->toString(),
            'claimed_at'             => self::optionalStamp($delivery->getClaimedAt()),
            'lease_until'            => self::optionalStamp($delivery->getLeaseUntil()),
            'attempt_count'          => $delivery->getAttemptCount(),
            'last_attempt_at'        => self::optionalStamp($delivery->getLastAttemptAt()),
            'last_outcome_at'        => self::optionalStamp($delivery->getLastOutcomeAt()),
            'last_failure'           => $delivery->getLastFailure()?->value
        ];
    }

    /**
     * Checks grant state independent of concrete hydration class or timezone
     */
    public static function matches(PasswordResetGrant $left, PasswordResetGrant $right): bool
    {
        return self::state($left) === self::state($right)
            && $left->getDelivery()->sameStateAs($right->getDelivery());
    }

    /**
     * Formats the UTC storage instant without truncating microseconds
     */
    public static function stamp(DateTimeImmutable $at): string
    {
        return $at->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }

    /**
     * Formats an optional UTC storage instant
     */
    private static function optionalStamp(?DateTimeImmutable $at): ?string
    {
        return $at === null ? null : self::stamp($at);
    }
}
