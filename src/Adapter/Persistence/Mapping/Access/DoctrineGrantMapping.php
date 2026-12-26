<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Mapping\Access;

use App\Adapter\Persistence\Type\GrantValueType;
use BackedEnum;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Types\Type;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\Persistence\Mapping\ClassMetadata as PersistenceMetadata;
use Doctrine\Persistence\Mapping\Driver\MappingDriver;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationDelivery;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationDeliveryId;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationGrant;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationGrantId;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationOrigin;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\CredentialDelivery;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\CredentialDeliveryClaimToken;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\CredentialDeliveryFailure;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\CredentialDeliveryStatus;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\EncryptedCredentialMaterial;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\PasswordResetDelivery;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\PasswordResetDeliveryId;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\PasswordResetGrant;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\PasswordResetGrantId;
use Fight\AccessControl\Domain\AccessControl\User\RecoveryAuthority;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Domain\Value\Internet\EmailAddress;

/**
 * Class DoctrineGrantMapping
 *
 * Maps installed package classes. Delivery shares the grant's physical row, joined by its unique ID.
 */
final class DoctrineGrantMapping implements MappingDriver
{
    public const string PACKAGE_NAMESPACE = 'Fight\\AccessControl\\Domain\\AccessControl';

    private const string UTC_INSTANT = 'account_grant_utc_instant';

    /**
     * Constructs DoctrineGrantMapping
     */
    public function __construct()
    {
        $instant = static fn(string $at): DateTimeImmutable => new DateTimeImmutable($at, new DateTimeZone('UTC'));
        $types = [
            self::UTC_INSTANT                   => $instant,
            ActivationGrantId::class            => ActivationGrantId::fromString(...),
            PasswordResetGrantId::class         => PasswordResetGrantId::fromString(...),
            ActivationDeliveryId::class         => ActivationDeliveryId::fromString(...),
            PasswordResetDeliveryId::class      => PasswordResetDeliveryId::fromString(...),
            UserId::class                       => UserId::fromString(...),
            EmailAddress::class                 => EmailAddress::fromString(...),
            EncryptedCredentialMaterial::class  => EncryptedCredentialMaterial::fromString(...),
            CredentialDeliveryClaimToken::class => CredentialDeliveryClaimToken::fromString(...)
        ];
        foreach ($types as $name => $restore) {
            if (!Type::hasType($name)) {
                Type::addType($name, new GrantValueType($restore));
            }
        }
    }

    /**
     * @inheritDoc
     */
    public function getAllClassNames(): array
    {
        return [ActivationGrant::class, PasswordResetGrant::class, ActivationDelivery::class,
            PasswordResetDelivery::class, RecoveryAuthority::class];
    }

    /**
     * @inheritDoc
     */
    public function isTransient(string $className): bool
    {
        return !in_array($className, $this->getAllClassNames(), true);
    }

    /**
     * @inheritDoc
     */
    public function loadMetadataForClass(string $className, PersistenceMetadata $metadata): void
    {
        assert($metadata instanceof ClassMetadata);
        if ($className === RecoveryAuthority::class) {
            $metadata->isEmbeddedClass = true;
            $this->field($metadata, 'authenticationVersion', 'authentication_version', 'bigint');
            $this->field($metadata, 'canonicalEmailRevision', 'canonical_revision', 'bigint');

            return;
        }

        $activation = $className === ActivationGrant::class || $className === ActivationDelivery::class;
        $metadata->setPrimaryTable(['name' => $activation ? 'activation_grants' : 'password_reset_grants']);
        // Immutable snapshots are updated only by the owning repositories' fenced DQL.
        $metadata->markReadOnly();
        if ($className === ActivationGrant::class || $className === PasswordResetGrant::class) {
            $this->grant($metadata, $activation);
        } else {
            $this->delivery($metadata, $activation);
        }
    }

    /**
     * Maps grant identity, authority and its same-row delivery association
     *
     * @phpstan-param ClassMetadata<object> $metadata
     */
    private function grant(ClassMetadata $metadata, bool $activation): void
    {
        $this->field($metadata, 'id', 'id', $activation ? ActivationGrantId::class : PasswordResetGrantId::class);
        $this->field($metadata, 'userId', 'user_id', UserId::class);
        $this->field($metadata, 'expiresAt', 'expires_at', self::UTC_INSTANT);
        $this->field($metadata, 'credentialHash', 'credential_hash', 'ascii_string');
        $this->field($metadata, 'revision', 'revision', 'bigint');
        $this->field($metadata, 'consumedAt', 'consumed_at', self::UTC_INSTANT, true);
        $this->field($metadata, 'revokedAt', 'revoked_at', self::UTC_INSTANT, true);
        if ($activation) {
            $this->field($metadata, 'origin', 'origin', 'ascii_string', enum: ActivationOrigin::class);
            $this->field($metadata, 'bootstrap', 'bootstrap', 'boolean');
        } else {
            $metadata->mapEmbedded([
                'fieldName' => 'authority', 'class' => RecoveryAuthority::class, 'columnPrefix' => false
            ]);
        }

        $metadata->mapOneToOne([
            'fieldName'    => 'delivery',
            'targetEntity' => $activation ? ActivationDelivery::class : PasswordResetDelivery::class,
            'joinColumns'  => [['name' => 'delivery_id', 'referencedColumnName' => 'delivery_id', 'nullable' => false]]
        ]);
    }

    /**
     * Maps delivery properties declared privately on the package's base delivery
     *
     * @phpstan-param ClassMetadata<object> $metadata
     */
    private function delivery(ClassMetadata $metadata, bool $activation): void
    {
        $fields = [
            ['id', 'delivery_id', $activation ? ActivationDeliveryId::class : PasswordResetDeliveryId::class],
            ['userId', 'user_id', UserId::class],
            ['expiresAt', 'expires_at', self::UTC_INSTANT],
            ['email', 'email', EmailAddress::class],
            ['encryptedMaterial', 'ciphertext', EncryptedCredentialMaterial::class, true],
            ['dueAt', 'due_at', self::UTC_INSTANT],
            ['status', 'status', 'ascii_string', false, CredentialDeliveryStatus::class],
            ['claimToken', 'claim_token', CredentialDeliveryClaimToken::class, true],
            ['claimedAt', 'claimed_at', self::UTC_INSTANT, true],
            ['leaseUntil', 'lease_until', self::UTC_INSTANT, true],
            ['attemptCount', 'attempt_count', 'bigint'],
            ['lastAttemptAt', 'last_attempt_at', self::UTC_INSTANT, true],
            ['lastOutcomeAt', 'last_outcome_at', self::UTC_INSTANT, true],
            ['lastFailure', 'last_failure', 'ascii_string', true, CredentialDeliveryFailure::class]
        ];
        foreach ($fields as $field) {
            [$name, $column, $type, $nullable, $enum] = $field + [3 => false, 4 => null];
            $this->field($metadata, $name, $column, $type, $nullable, $enum, CredentialDelivery::class);
        }
    }

    /**
     * Maps a private package property to an existing column
     *
     * @phpstan-param ClassMetadata<object> $metadata
     * @phpstan-param class-string<BackedEnum>|null $enum
     * @phpstan-param class-string|null $declared
     */
    private function field(
        ClassMetadata $metadata,
        string $name,
        string $column,
        string $type,
        bool $nullable = false,
        ?string $enum = null,
        ?string $declared = null
    ): void {
        $metadata->mapField(array_filter([
            'fieldName'  => $name,
            'columnName' => $column,
            'type'       => $type,
            'id'         => $name === 'id',
            'nullable'   => $nullable,
            'enumType'   => $enum,
            'declared'   => $declared
        ], static fn(mixed $value): bool => $value !== null));
    }
}
