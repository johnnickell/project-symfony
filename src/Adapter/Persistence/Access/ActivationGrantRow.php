<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Access;

use DateTimeImmutable;
use DateTimeZone;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationGrant;

/**
 * Class ActivationGrantRow
 *
 * Serializes activation state for an immediate insert and exact state comparisons.
 */
final class ActivationGrantRow
{
    /**
     * Maps all stored state for persistence and predecessor comparison
     *
     * @return array<string, int|string|null>
     */
    public static function toDatabaseRow(ActivationGrant $activationGrant): array
    {
        $activationDelivery = $activationGrant->getDelivery();

        return [
            'id'              => $activationGrant->getId()->toString(),
            'user_id'         => $activationGrant->getUserId()->toString(),
            'delivery_id'     => $activationDelivery->getId()->toString(),
            'credential_hash' => $activationGrant->getCredentialHash(),
            'origin'          => $activationGrant->getOrigin()->value,
            'bootstrap'       => (int) $activationGrant->isBootstrap(),
            'revision'        => $activationGrant->getRevision(),
            'email'           => $activationDelivery->getEmail()->canonical(),
            'expires_at'      => self::formatTimestamp($activationGrant->getExpiresAt()),
            'consumed_at'     => self::formatOptionalTimestamp($activationGrant->getConsumedAt()),
            'revoked_at'      => self::formatOptionalTimestamp($activationGrant->getRevokedAt()),
            'ciphertext'      => $activationDelivery->getEncryptedMaterial()?->reveal(),
            'due_at'          => self::formatTimestamp($activationDelivery->getDueAt()),
            'status'          => $activationDelivery->getStatus()->value,
            'claim_token'     => $activationDelivery->getClaimToken()?->toString(),
            'claimed_at'      => self::formatOptionalTimestamp($activationDelivery->getClaimedAt()),
            'lease_until'     => self::formatOptionalTimestamp($activationDelivery->getLeaseUntil()),
            'attempt_count'   => $activationDelivery->getAttemptCount(),
            'last_attempt_at' => self::formatOptionalTimestamp($activationDelivery->getLastAttemptAt()),
            'last_outcome_at' => self::formatOptionalTimestamp($activationDelivery->getLastOutcomeAt()),
            'last_failure'    => $activationDelivery->getLastFailure()?->value
        ];
    }

    /**
     * Checks full grant and delivery state, including ownership and instants
     */
    public static function matches(ActivationGrant $expectedGrant, ActivationGrant $currentGrant): bool
    {
        return self::toDatabaseRow($expectedGrant) === self::toDatabaseRow($currentGrant)
            && $expectedGrant->getDelivery()->sameStateAs($currentGrant->getDelivery());
    }

    /**
     * Formats the UTC storage instant without truncating microseconds
     */
    public static function formatTimestamp(DateTimeImmutable $timestamp): string
    {
        return $timestamp->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }

    /**
     * Formats an optional UTC storage instant
     */
    private static function formatOptionalTimestamp(?DateTimeImmutable $timestamp): ?string
    {
        return $timestamp === null ? null : self::formatTimestamp($timestamp);
    }
}
