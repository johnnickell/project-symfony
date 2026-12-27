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
    public const array TEXT_ERRORS = [
        'required'   => 'Enter your %s.',
        'type'       => 'Enter text.',
        'min_length' => 'Enter your %s.',
        'max_length' => 'Enter no more than %2$d characters.'
    ];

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
