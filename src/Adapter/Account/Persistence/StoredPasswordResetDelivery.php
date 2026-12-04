<?php

declare(strict_types=1);

namespace App\Adapter\Account\Persistence;

use DateTimeImmutable;
use DateTimeZone;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\CredentialDeliveryClaimToken;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\CredentialDeliveryFailure;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\CredentialDeliveryStatus;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\EncryptedCredentialMaterial;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\PasswordResetDelivery;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\PasswordResetDeliveryId;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use SensitiveParameter;

/**
 * Class StoredPasswordResetDelivery
 *
 * Restores the complete released delivery state without decrypting it.
 *
 * @phpstan-type DeliveryRow array{
 *     delivery_id: string, user_id: string, email: string, ciphertext: ?string, expires_at: string,
 *     due_at: string, status: string, claim_token: ?string, claimed_at: ?string, lease_until: ?string,
 *     attempt_count: int|numeric-string, last_attempt_at: ?string, last_outcome_at: ?string, last_failure: ?string, ...
 * }
 */
final class StoredPasswordResetDelivery extends PasswordResetDelivery
{
    /**
     * Restores all delivery fields from a single grant row
     *
     * @phpstan-param DeliveryRow $row
     */
    public static function fromRow(#[SensitiveParameter] array $row): self
    {
        $utc = new DateTimeZone('UTC');
        $optional = static fn(?string $value): ?DateTimeImmutable =>
            $value === null ? null : new DateTimeImmutable($value, $utc);

        return new self(
            PasswordResetDeliveryId::fromString($row['delivery_id']),
            UserId::fromString($row['user_id']),
            EmailAddress::fromString($row['email']),
            $row['ciphertext'] === null ? null : EncryptedCredentialMaterial::fromString($row['ciphertext']),
            new DateTimeImmutable($row['expires_at'], $utc),
            new DateTimeImmutable($row['due_at'], $utc),
            CredentialDeliveryStatus::from($row['status']),
            $row['claim_token'] === null ? null : CredentialDeliveryClaimToken::fromString($row['claim_token']),
            $optional($row['claimed_at']),
            $optional($row['lease_until']),
            (int) $row['attempt_count'],
            $optional($row['last_attempt_at']),
            $optional($row['last_outcome_at']),
            $row['last_failure'] === null ? null : CredentialDeliveryFailure::from($row['last_failure'])
        );
    }
}
