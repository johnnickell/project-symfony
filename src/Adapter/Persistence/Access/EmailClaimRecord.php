<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Access;

/**
 * Class EmailClaimRecord
 *
 * Maps the shared canonical and reservation index without granting authority to a reservation.
 */
final class EmailClaimRecord
{
    private string $email;
    private string $userId;
}
