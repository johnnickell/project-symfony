<?php

declare(strict_types=1);

use App\Adapter\Kernel;

require_once dirname(__DIR__, 2).'/vendor/autoload_runtime.php';

// Use the Console's Symfony Runtime, Dotenv and bare Kernel with a read-only database check.
return static function (array $context): never {
    $expected = $_SERVER['argv'][2] ?? '';
    if ('--env='.$context['APP_ENV'] !== ($_SERVER['argv'][1] ?? '') || $expected === '') {
        exit(1);
    }
    $configured = $_SERVER['APP_ORIGIN'] ?? $_ENV['APP_ORIGIN'] ?? $expected;
    if ($configured !== $expected) {
        exit(3);
    }

    $kernel = new Kernel($context['APP_ENV'], false);
    try {
        $kernel->boot();
        $account = $kernel->getContainer()->get('doctrine')->getConnection('account');
        $target = $account->fetchAssociative(<<<'SQL'
            SELECT current_database() AS name, current_setting('cluster_name') AS project, current_schema() AS schema
            SQL);
    } catch (Throwable) {
        exit(4);
    }
    exit($target === [
        'name' => 'symfony_account',
        'project' => $_SERVER['argv'][3] ?? '',
        'schema' => 'public',
    ] ? 0 : 4);
};
