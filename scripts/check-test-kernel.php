<?php

declare(strict_types=1);

use App\Adapter\Kernel;

try {
    require dirname(__DIR__).'/vendor/autoload.php';

    $kernel = new Kernel('test', false);
    try {
        $kernel->boot();
        $environment = $kernel->getContainer()->getParameter('kernel.environment');
    } finally {
        $kernel->shutdown();
    }
} catch (Throwable $error) {
    fwrite(STDERR, 'Unable to check the live non-debug Symfony test kernel: '.$error::class.PHP_EOL);
    exit(1);
}

if ($environment !== 'test') {
    fwrite(STDERR, 'Expected kernel.environment=test in the running Symfony test container.'.PHP_EOL);
    exit(1);
}

fwrite(STDOUT, 'Non-debug Symfony test kernel booted: kernel.environment=test'.PHP_EOL);
