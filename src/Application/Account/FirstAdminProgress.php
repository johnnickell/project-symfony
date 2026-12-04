<?php

declare(strict_types=1);

namespace App\Application\Account;

use Closure;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationGrant;
use Fight\AccessControl\Domain\AccessControl\Role\Role;
use Fight\Common\Domain\Value\Internet\EmailAddress;

/**
 * Interface FirstAdminProgress
 *
 * Fences reservation and asserts committed evidence without exposing audit records
 */
interface FirstAdminProgress
{
    /**
     * Records one canonical address ever and commits installation work with the new reservation
     *
     * @phpstan-param Closure(): void $initialize
     */
    public function reserve(EmailAddress $email, Closure $initialize): FirstAdminReservation;

    /**
     * Checks the exact committed invitation for the reserved identity and generation
     */
    public function invited(FirstAdminReservation $reservation, ActivationGrant $grant): bool;

    /**
     * Checks exact committed assignment evidence and marks the reservation complete
     */
    public function complete(FirstAdminReservation $reservation, Role $role): void;
}
