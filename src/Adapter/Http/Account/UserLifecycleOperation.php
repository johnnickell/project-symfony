<?php

declare(strict_types=1);

namespace App\Adapter\Http\Account;

use Fight\AccessControl\Domain\AccessControl\User\Command\DisableUser;
use Fight\AccessControl\Domain\AccessControl\User\Command\EnableUser;
use Fight\AccessControl\Domain\AccessControl\User\Command\RestoreUser;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\AccessControl\Domain\AccessControl\User\UserState;
use Fight\Common\Application\Error\Exception\InvalidInput;

/**
 * Enum UserLifecycleOperation
 *
 * Binds each supported lifecycle route to its own permission and intent.
 */
enum UserLifecycleOperation: string
{
    case DISABLE = 'disable';
    case ENABLE = 'enable';
    case RESTORE = 'restore';

    public const array PERMISSIONS = [
        'disable' => 'DISABLE_USERS',
        'enable'  => 'ENABLE_USERS',
        'restore' => 'RESTORE_USERS'
    ];

    /**
     * Returns the operation's independent authority
     */
    public function permission(): string
    {
        return self::PERMISSIONS[$this->value];
    }

    /**
     * Maps a confirmed, exact-shape lifecycle request to the released command
     *
     * @phpstan-param array<string, mixed> $body
     */
    public function command(UserId $actor, UserId $target, array $body): DisableUser|EnableUser|RestoreUser
    {
        if (($body['confirm'] ?? null) !== true || count($body) !== ($this === self::RESTORE ? 2 : 1)) {
            throw new InvalidInput();
        }

        return match ($this) {
            self::DISABLE => new DisableUser($actor, $target),
            self::ENABLE  => new EnableUser($actor, $target),
            self::RESTORE => new RestoreUser(
                $actor,
                $target, match ($body['restoration_state'] ?? null) {
                'active'             => UserState::ACTIVE,
                'pending_activation' => UserState::PENDING_ACTIVATION,
                default              => throw new InvalidInput()
                }
            )
        };
    }
}
