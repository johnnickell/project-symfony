<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Account;

use DateTimeImmutable;
use DateTimeZone;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationGrant;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationGrantId;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationOrigin;
use SensitiveParameter;

/**
 * Class StoredActivationGrant
 *
 * Maps a complete activation generation, including origin after material erasure.
 *
 * @phpstan-import-type DeliveryRow from StoredActivationDelivery
 * @phpstan-type GrantRow DeliveryRow&array{
 *     id: string, origin: string, credential_hash: string, consumed_at: ?string, revoked_at: ?string,
 *     revision: int|numeric-string, ...
 * }
 */
final class StoredActivationGrant extends ActivationGrant
{
    /**
     * Restores a generation using its explicitly persisted origin
     *
     * @phpstan-param GrantRow $row
     */
    public static function fromRow(#[SensitiveParameter] array $row): self
    {
        $utc = new DateTimeZone('UTC');
        $delivery = StoredActivationDelivery::fromRow($row);

        return new self(
            ActivationOrigin::from($row['origin']),
            ActivationGrantId::fromString($row['id']),
            $delivery->getUserId(),
            $row['credential_hash'],
            $delivery->getExpiresAt(),
            $delivery,
            $row['consumed_at'] === null ? null : new DateTimeImmutable($row['consumed_at'], $utc),
            $row['revoked_at'] === null ? null : new DateTimeImmutable($row['revoked_at'], $utc),
            (int) $row['revision']
        );
    }

    /**
     * Maps all stored state for persistence and predecessor comparison
     *
     * @return array<string, int|string|null>
     */
    public static function state(ActivationGrant $grant): array
    {
        $delivery = $grant->getDelivery();

        return [
            'id'              => $grant->getId()->toString(),
            'user_id'         => $grant->getUserId()->toString(),
            'delivery_id'     => $delivery->getId()->toString(),
            'credential_hash' => $grant->getCredentialHash(),
            'origin'          => $grant->getOrigin()->value,
            'revision'        => $grant->getRevision(),
            'email'           => $delivery->getEmail()->canonical(),
            'expires_at'      => self::stamp($grant->getExpiresAt()),
            'consumed_at'     => self::optionalStamp($grant->getConsumedAt()),
            'revoked_at'      => self::optionalStamp($grant->getRevokedAt()),
            'ciphertext'      => $delivery->getEncryptedMaterial()?->reveal(),
            'due_at'          => self::stamp($delivery->getDueAt()),
            'status'          => $delivery->getStatus()->value,
            'claim_token'     => $delivery->getClaimToken()?->toString(),
            'claimed_at'      => self::optionalStamp($delivery->getClaimedAt()),
            'lease_until'     => self::optionalStamp($delivery->getLeaseUntil()),
            'attempt_count'   => $delivery->getAttemptCount(),
            'last_attempt_at' => self::optionalStamp($delivery->getLastAttemptAt()),
            'last_outcome_at' => self::optionalStamp($delivery->getLastOutcomeAt()),
            'last_failure'    => $delivery->getLastFailure()?->value
        ];
    }

    /**
     * Checks full grant and delivery state, including ownership and instants
     */
    public static function matches(ActivationGrant $left, ActivationGrant $right): bool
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
