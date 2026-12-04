<?php

declare(strict_types=1);

namespace App\Application\Account;

use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Domain\Messaging\MessageId;

/**
 * Class FirstAdminReservation
 *
 * Binds the exclusive identity to the actual invitation and assignment messages
 */
final readonly class FirstAdminReservation
{
    /**
     * Constructs FirstAdminReservation
     */
    public function __construct(
        public UserId $userId,
        public MessageId $invite,
        public MessageId $assign,
        public bool $complete
    ) {
    }
}
