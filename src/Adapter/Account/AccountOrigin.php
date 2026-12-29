<?php

declare(strict_types=1);

namespace App\Adapter\Account;

/**
 * Class AccountOrigin
 *
 * Validates the canonical HTTPS origin used to construct account links.
 */
final class AccountOrigin
{
    /**
     * Checks the exact HTTPS origin without a path or explicit default port
     */
    public static function isCanonicalHttps(?string $origin): bool
    {
        $label = '[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?';
        $host = "~\Ahttps://(?:$label\.)*$label(?::([1-9][0-9]{0,4}))?\z~";

        return !(
            $origin === null || strlen($origin) > 261 || preg_match($host, $origin, $parts) !== 1
            || (isset($parts[1]) && (strlen($origin) > 253 || (int) $parts[1] > 65535 || $parts[1] === '443'))
        );
    }
}
