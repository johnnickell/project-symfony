<?php

declare(strict_types=1);

namespace App\Adapter\Console;

/**
 * Class LocalCheckoutOrigin
 *
 * Confirms the native Console's verified origin is local to the selected checkout.
 */
final class LocalCheckoutOrigin
{
    /**
     * Checks the exact verified loopback or enrolled local origin
     */
    public static function matches(?string $configuredOrigin, ?string $verifiedCheckoutOrigin): bool
    {
        $hostnameLabelPattern = '[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?';
        $loopbackOriginPattern = "$hostnameLabelPattern\.localhost:([1-9][0-9]{3,4})";
        $enrolledOriginPattern = "(?:task-[0-9]{5}-[a-f0-9]{10}\.)?local\.(?:$hostnameLabelPattern\.)+[a-z]{2,63}";

        $checkoutOriginPattern = "~\Ahttps://(?:$loopbackOriginPattern|$enrolledOriginPattern)\z~";

        return !(
            $configuredOrigin === null || $configuredOrigin !== $verifiedCheckoutOrigin
            || strlen($configuredOrigin) > 261 // https:// plus at most 253 hostname bytes.
            || preg_match($checkoutOriginPattern, $configuredOrigin, $originMatches) !== 1
            || (isset($originMatches[1]) && ((int) $originMatches[1] < 1024 || (int) $originMatches[1] > 65535))
        );
    }
}
