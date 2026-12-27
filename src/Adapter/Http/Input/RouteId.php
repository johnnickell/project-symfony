<?php

declare(strict_types=1);

namespace App\Adapter\Http\Input;

use Fight\Common\Application\Error\Exception\InvalidInput;

/**
 * Class RouteId
 *
 * Validates the API's canonical route UUIDs before constructing typed IDs.
 */
final class RouteId
{
    /**
     * Rejects route identity spellings outside the public UUID contract
     */
    public static function canonical(string $id): string
    {
        if (preg_match('/\A[a-f0-9]{8}-[a-f0-9]{4}-[1-8][a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}\z/', $id) !== 1) {
            throw new InvalidInput();
        }

        return $id;
    }
}
