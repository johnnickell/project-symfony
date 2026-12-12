<?php

declare(strict_types=1);

namespace App\Adapter\Http\Input\Account;

use Fight\Common\Application\Error\Exception\InvalidInput;
use Fight\Common\Domain\Repository\Pagination;
use Symfony\Component\HttpFoundation\Request;

/**
 * Class SessionPageInput
 */
final class SessionPageInput
{
    /**
     * Validates at most one value for each supported bounded page parameter
     */
    public static function parse(Request $request): Pagination
    {
        $raw = explode('?', $request->getRequestUri(), 2)[1] ?? '';
        $parsed = [];
        if ($raw !== '') {
            if (strlen($raw) > 64) {
                throw new InvalidInput();
            }

            foreach (explode('&', $raw) as $pair) {
                if (
                    preg_match('/\A(page|per_page)=([0-9]{1,4})\z/', $pair, $parts) !== 1 || isset($parsed[$parts[1]])
                ) {
                    throw new InvalidInput();
                }

                $value = (int) $parts[2];
                if ($value < 1 || $value > ($parts[1] === 'page' ? 1000 : 100)) {
                    throw new InvalidInput();
                }

                $parsed[$parts[1]] = $value;
            }
        }

        return Pagination::strict($parsed['page'] ?? 1, $parsed['per_page'] ?? 25);
    }
}
