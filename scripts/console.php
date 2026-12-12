<?php

declare(strict_types=1);

use App\Adapter\Kernel;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use SymfonyStarter\Runtime\VerifiedOrigin;

require_once __DIR__.'/Runtime/VerifiedOrigin.php';
require_once dirname(__DIR__).'/vendor/autoload_runtime.php';

return static function (array $context): Application {
    if ($context['APP_ENV'] === 'local') {
        // Only the checkout's account readiness procedure writes this binding.
        $path = dirname(__DIR__).'/var/account/verified-origin';
        $_SERVER['APP_VERIFIED_ACCOUNT_ORIGIN'] = VerifiedOrigin::read($path) ?? '';
        $_SERVER['APP_ORIGIN'] ??= $_ENV['APP_ORIGIN'] ?? $_SERVER['APP_VERIFIED_ACCOUNT_ORIGIN'];
    }

    return new Application(new Kernel($context['APP_ENV'], (bool) $context['APP_DEBUG']));
};
