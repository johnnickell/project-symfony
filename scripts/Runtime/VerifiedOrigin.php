<?php

declare(strict_types=1);

namespace SymfonyStarter\Runtime;

final class VerifiedOrigin
{
    private const int MAX_ORIGIN_BYTES = 261; // https:// plus a 253-byte hostname.

    public static function read(string $path): ?string
    {
        if (!is_file($path) || is_link($path)) {
            return null;
        }

        // Allow one final LF and read one more byte to detect overflow, not accept a prefix.
        $limit = self::MAX_ORIGIN_BYTES + 2;
        $record = @file_get_contents($path, length: $limit);
        if ($record === false || strlen($record) >= $limit) {
            return null;
        }

        $origin = str_ends_with($record, "\n") ? substr($record, 0, -1) : $record;

        return strlen($origin) <= self::MAX_ORIGIN_BYTES && preg_match('/\A[!-~]+\z/', $origin) === 1 ? $origin : null;
    }
}
