<?php

declare(strict_types=1);

use App\Adapter\Http\Middleware\AccountWebKernel;
use App\Adapter\Kernel;

// Only the private loopback edge sets this FastCGI parameter; request headers cannot set it.
$privateDiagnostics = ($_SERVER['LOCAL_PRIVATE_DIAGNOSTICS'] ?? null) === '1';
if (!$privateDiagnostics) {
    // Pin the Runtime itself, before it can register debug handlers or load dotenv defaults.
    $options = $_SERVER['APP_RUNTIME_OPTIONS'] ?? $_ENV['APP_RUNTIME_OPTIONS'] ?? [];
    if (is_string($options)) {
        $options = json_decode($options, true, flags: JSON_THROW_ON_ERROR);
    }
    $options['debug'] = false;
    $_SERVER['APP_RUNTIME_OPTIONS'] = $options;
}

require_once dirname(__DIR__).'/vendor/autoload_runtime.php';

return static function (array $context) use ($privateDiagnostics): AccountWebKernel {
    $environment = $context['APP_ENV'];
    $localDev = $privateDiagnostics && $environment === 'dev';
    // Keep the selected dotenv environment but never reuse dev/test compiled state on a public web path.
    if (!$localDev && in_array($environment, ['dev', 'test'], true)) {
        $environment = 'prod';
    }

    return new AccountWebKernel(new Kernel($environment, $localDev && (bool) $context['APP_DEBUG']));
};
