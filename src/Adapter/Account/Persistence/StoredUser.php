<?php

declare(strict_types=1);

namespace App\Adapter\Account\Persistence;

use DateTimeImmutable;
use DateTimeZone;
use Fight\AccessControl\Domain\AccessControl\Role\RoleId;
use Fight\AccessControl\Domain\AccessControl\User\PasswordHash;
use Fight\AccessControl\Domain\AccessControl\User\User;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\AccessControl\Domain\AccessControl\User\UserState;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use UnexpectedValueException;

/**
 * Class StoredUser
 *
 * Maps the complete released Human identity state to the account store.
 *
 * @phpstan-type UserRow array{id: string, email: string, pending_email: ?string, state: string,
 *     password_hash: ?string, authentication_version: int|numeric-string, auth_revision: int|numeric-string,
 *     canonical_revision: int|numeric-string, reservation_revision: int|numeric-string,
 *     assignment_revision: int|numeric-string, role_ids: string, created_at: string, updated_at: string}
 */
final class StoredUser extends User
{
    /**
     * Restores one complete identity with independent assignment state
     *
     * @phpstan-param UserRow $row
     */
    public static function fromRow(array $row): self
    {
        $roles = json_decode($row['role_ids'], flags: JSON_THROW_ON_ERROR);
        if (
            !is_array($roles) || !array_is_list($roles)
            || !array_all($roles, static fn(mixed $id): bool => is_string($id))
        ) {
            throw new UnexpectedValueException('Stored User assignments must be a list of Role IDs.');
        }

        $utc = new DateTimeZone('UTC');

        return new self(
            UserId::fromString($row['id']),
            EmailAddress::fromString($row['email']),
            UserState::from($row['state']),
            new DateTimeImmutable($row['created_at'], $utc),
            new DateTimeImmutable($row['updated_at'], $utc),
            $row['password_hash'] === null ? null : PasswordHash::fromString($row['password_hash']),
            (int) $row['authentication_version'],
            (int) $row['auth_revision'],
            array_map(RoleId::fromString(...), $roles),
            (int) $row['assignment_revision'],
            $row['pending_email'] === null ? null : EmailAddress::fromString($row['pending_email']),
            (int) $row['reservation_revision'],
            (int) $row['canonical_revision']
        );
    }

    /**
     * Maps complete state with deterministic Role-set and UTC timestamp encoding
     *
     * @return array<string, int|string|null>
     */
    public static function state(User $user): array
    {
        return [
            'id'                     => $user->getId()->toString(),
            'email'                  => $user->getEmail()->toString(),
            'pending_email'          => $user->getPendingEmailChange()?->toString(),
            'state'                  => $user->getState()->value,
            'password_hash'          => $user->getPasswordHash()?->toString(),
            'authentication_version' => $user->getAuthenticationVersion(),
            'auth_revision'          => $user->getAuthenticationAuthorityRevision(),
            'canonical_revision'     => $user->getCanonicalEmailRevision(),
            'reservation_revision'   => $user->getEmailChangeReservationRevision(),
            'assignment_revision'    => $user->getAuthorizationAssignmentRevision(),
            'role_ids'               => json_encode(self::roleIds($user), JSON_THROW_ON_ERROR),
            'created_at'             => self::timestamp($user->getCreatedAt()),
            'updated_at'             => self::timestamp($user->getUpdatedAt())
        ];
    }

    /**
     * Returns the sorted serialized assignment set
     *
     * @return list<string>
     */
    public static function roleIds(User $user): array
    {
        $ids = array_map(static fn(RoleId $id): string => $id->toString(), $user->getRoleIds());
        sort($ids, SORT_STRING);

        return $ids;
    }

    /**
     * Returns the sorted set of occupied canonical email keys
     *
     * @return list<string>
     */
    public static function emailClaims(User $user): array
    {
        $keys = [$user->getEmail()->canonical()];
        $pending = $user->getPendingEmailChange();
        if ($pending instanceof EmailAddress) {
            $keys[] = $pending->canonical();
        }

        sort($keys, SORT_STRING);

        return $keys;
    }

    /**
     * Serializes a UTC timestamp without losing microseconds
     */
    private static function timestamp(DateTimeImmutable $at): string
    {
        return $at->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }
}
