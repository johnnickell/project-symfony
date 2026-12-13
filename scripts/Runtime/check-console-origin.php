<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2).'/vendor/autoload_runtime.php';

// Use the Console's Symfony Runtime and Dotenv without booting the Kernel or dispatching a command.
return static function (array $context): never {
    $expected = $_SERVER['argv'][2] ?? '';
    if ('--env='.$context['APP_ENV'] !== ($_SERVER['argv'][1] ?? '') || $expected === '') {
        exit(1);
    }
    $configured = $_SERVER['APP_ORIGIN'] ?? $_ENV['APP_ORIGIN'] ?? $expected;
    exit($configured === $expected ? 0 : 3);
};
