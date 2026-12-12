<?php

declare(strict_types=1);

use App\Adapter\Kernel;
use Symfony\Bundle\FrameworkBundle\Console\Application;

require_once dirname(__DIR__).'/vendor/autoload_runtime.php';

return static function (array $context): Application {
    if ($context['APP_ENV'] === 'local') {
        // Only the checkout's account readiness procedure writes this binding.
        $path = dirname(__DIR__).'/var/account/verified-origin';
        // Read one byte beyond https://, a 253-byte hostname and the final newline; never trust a prefix.
        $limit = 263;
        $origin = is_file($path) && !is_link($path) ? @file_get_contents($path, length: $limit) : false;
        $_SERVER['APP_VERIFIED_ACCOUNT_ORIGIN'] = $origin === false || strlen($origin) >= $limit ? '' : rtrim($origin, "\n");
        $_SERVER['APP_ORIGIN'] ??= $_ENV['APP_ORIGIN'] ?? $_SERVER['APP_VERIFIED_ACCOUNT_ORIGIN'];
    }

    return new Application(new Kernel($context['APP_ENV'], (bool) $context['APP_DEBUG']));
};
