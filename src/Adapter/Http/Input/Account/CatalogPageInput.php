<?php

declare(strict_types=1);

namespace App\Adapter\Http\Input\Account;

use Fight\Common\Application\Error\Exception\InvalidInput;
use Fight\Common\Domain\Repository\Pagination;

/**
 * Class CatalogPageInput
 */
final class CatalogPageInput
{
    /**
     * Maps only exact, unambiguous public query parameters into bounded paging
     */
    public static function parse(string $uri, bool $sortByName): Pagination
    {
        $query = explode('?', $uri, 2)[1] ?? '';
        if (strlen($query) > 256) {
            throw new InvalidInput();
        }

        $input = [];
        foreach ($query === '' ? [] : explode('&', $query) as $part) {
            [$label, $value] = array_pad(explode('=', $part, 2), 2, '');
            $label = urldecode($label);
            if (!in_array($label, ['page', 'per_page', 'sort', 'order'], true) || isset($input[$label])) {
                throw new InvalidInput();
            }

            $input[$label] = urldecode($value);
        }

        $page = self::boundedNumber($input['page'] ?? '1', 1000);
        $size = self::boundedNumber($input['per_page'] ?? '25', 100);
        $sort = match ($input['sort'] ?? 'Created') {
            'ID'      => 'id',
            'Created' => 'created_at',
            'Name'    => $sortByName ? 'name' : throw new InvalidInput(),
            default   => throw new InvalidInput()
        };
        $order = $input['order'] ?? 'asc';
        if ($order !== 'asc' && $order !== 'desc') {
            throw new InvalidInput();
        }

        return Pagination::strict($page, $size, [$sort => $order]);
    }

    /**
     * Checks positive decimal bounds before constructing Pagination
     */
    private static function boundedNumber(string $value, int $max): int
    {
        if (!ctype_digit($value) || (int) $value < 1 || (int) $value > $max) {
            throw new InvalidInput();
        }

        return (int) $value;
    }
}
