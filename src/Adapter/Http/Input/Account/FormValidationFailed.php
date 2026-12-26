<?php

declare(strict_types=1);

namespace App\Adapter\Http\Input\Account;

use Fight\Common\Application\Error\Exception\InvalidInput;

/**
 * Class FormValidationFailed
 *
 * Carries only public form messages selected from the Action's validation declaration
 */
final class FormValidationFailed extends InvalidInput
{
    /**
     * Constructs FormValidationFailed
     *
     * @param array<string, list<string>> $fields
     */
    public function __construct(public readonly array $fields)
    {
        parent::__construct();
    }
}
