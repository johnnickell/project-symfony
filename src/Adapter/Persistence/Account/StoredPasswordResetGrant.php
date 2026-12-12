<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Account;

use DateTimeImmutable;
use DateTimeZone;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\PasswordResetGrant;
use Fight\AccessControl\Domain\AccessControl\User\RecoveryAuthority;

/**
 * Class StoredPasswordResetGrant
 *
 * Serializes reset state and invokes the package constructor checks that ORM hydration bypasses.
 * This class is not mapped and is never returned to callers.
 */
final class StoredPasswordResetGrant extends PasswordResetGrant
{
    /**
     * Checks the installed package's invariants without copying their rules
     */
    public static function assertValid(PasswordResetGrant $grant): void
    {
        $authority = $grant->getAuthority();
        new self(
            $grant->getId(),
            $grant->getUserId(),
            $grant->getCredentialHash(),
            $grant->getExpiresAt(),
            $grant->getDelivery(),
            new RecoveryAuthority($authority->getAuthenticationVersion(), $authority->getCanonicalEmailRevision()),
            $grant->getConsumedAt(),
            $grant->getRevokedAt(),
            $grant->getRevision()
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
