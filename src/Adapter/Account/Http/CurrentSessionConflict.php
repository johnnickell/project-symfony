<?php

declare(strict_types=1);

namespace App\Adapter\Account\Http;

use Fight\Common\Application\Error\Exception\StateConflict;

/**
 * Class CurrentSessionConflict
 *
 * Identifies a self-service request that must use Logout instead
 */
final class CurrentSessionConflict extends StateConflict
{
}
