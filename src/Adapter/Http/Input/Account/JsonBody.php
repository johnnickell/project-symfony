<?php

declare(strict_types=1);

namespace App\Adapter\Http\Input\Account;

use Attribute;

/**
 * Class JsonBody
 *
 * Marks validation against the bounded original JSON body, not Symfony's form bag.
 */
#[Attribute(Attribute::TARGET_METHOD)]
final class JsonBody
{
}
