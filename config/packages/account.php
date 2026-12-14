<?php

declare(strict_types=1);

use App\Adapter\Persistence\Account\AccountDatabasePassword;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $container): void {
    $container->extension('framework', ['scheduler' => true]);
    $container->parameters()
        ->set('env(ACCOUNT_DATABASE_HOST)', 'database')
        ->set('env(ACCOUNT_DATABASE_PORT)', '3306')
        ->set('env(ACCOUNT_DATABASE_NAME)', 'symfony_account')
        ->set('env(ACCOUNT_DATABASE_USER)', 'symfony_app')
        ->set('env(ACCOUNT_DATABASE_PASSWORD_FILE)', '%kernel.project_dir%/var/account/mysql-app');
    $account = [
        'driver'         => 'pdo_mysql',
        'host'           => '%env(ACCOUNT_DATABASE_HOST)%',
        'port'           => '%env(int:ACCOUNT_DATABASE_PORT)%',
        'dbname'         => '%env(ACCOUNT_DATABASE_NAME)%',
        'user'           => '%env(ACCOUNT_DATABASE_USER)%',
        'charset'        => 'utf8mb4',
        'server_version' => '8.4.13',
        // Account queries bind recovery and authentication material.
        'logging'        => false,
        'profiling'      => false
    ];
    $container->services()->set(AccountDatabasePassword::class)
        ->args(['%env(resolve:ACCOUNT_DATABASE_PASSWORD_FILE)%'])
        ->tag('doctrine.middleware', ['connection' => 'account'])
        ->tag('doctrine.middleware', ['connection' => 'account_admission']);
    $container->extension('doctrine', [
        'dbal' => ['connections' => ['account' => $account, 'account_admission' => $account]],
        'orm'  => ['entity_managers' => ['default' => ['connection' => 'account']]]
    ]);
    $container->extension('doctrine_migrations', [
        'connection'       => 'account',
        'migrations_paths' => ['App\Migrations' => '%kernel.project_dir%/database/migrations']
    ]);
};
