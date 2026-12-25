<?php

declare(strict_types=1);

namespace App\Adapter\Console\Account;

/**
 * Class LocalAccountOrigin
 *
 * Confirms the native Console's verified origin is local to the selected checkout.
 */
final class LocalAccountOrigin
{
    /**
     * Checks the exact verified loopback or enrolled local origin
     */
    public static function matches(?string $origin, ?string $verifiedOrigin): bool
    {
        $label = '[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?';
        $loopback = "$label\.localhost:([1-9][0-9]{3,4})";
        $fight = "(?:task-[0-9]{5}-[a-f0-9]{10}\.)?local\.(?:$label\.)+[a-z]{2,63}";

        return !(
            $origin === null || $origin !== $verifiedOrigin
            || strlen($origin) > 261 // https:// plus at most 253 hostname bytes.
            || preg_match("~\Ahttps://(?:$loopback|$fight)\z~", $origin, $parts) !== 1
            || (isset($parts[1]) && ((int) $parts[1] < 1024 || (int) $parts[1] > 65535))
        );
    }
}
