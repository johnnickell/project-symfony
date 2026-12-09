<?php

declare(strict_types=1);

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $container): void {
    $container->extension('framework', ['scheduler' => true]);
    $container->parameters()->set('env(ACCOUNT_DATABASE_PASSWORD_FILE)', '%kernel.project_dir%/var/account/mysql-app');
    $account = [
        'driver'         => 'pdo_mysql',
        'host'           => 'database',
        'dbname'         => 'symfony_account',
        'user'           => 'symfony_app',
        'password'       => '%env(trim:file:resolve:ACCOUNT_DATABASE_PASSWORD_FILE)%',
        'charset'        => 'utf8mb4',
        'server_version' => '8.4.13',
        // Account queries bind recovery and authentication material.
        'logging'        => false,
        'profiling'      => false
    ];
    $container->extension('doctrine', [
        'dbal' => ['connections' => ['account' => $account, 'account_admission' => $account]],
        'orm'  => ['entity_managers' => ['default' => ['connection' => 'account']]]
    ]);
    $container->extension('doctrine_migrations', [
        'connection'       => 'account',
        'migrations_paths' => ['App\Migrations' => '%kernel.project_dir%/database/migrations']
    ]);
};
