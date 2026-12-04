<?php

declare(strict_types=1);

namespace App\Adapter\Account\Http;

use Fight\Common\Application\Error\Exception\RuleViolation;

/**
 * Class NewPasswordRejected
 *
 * Signals password guidance without preserving the candidate or rejection detail
 */
final class NewPasswordRejected extends RuleViolation
{
}
