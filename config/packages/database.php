<?php

declare(strict_types=1);

use App\Adapter\Persistence\DatabasePassword;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $container): void {
    $container->parameters()
        ->set('env(DATABASE_HOST)', 'database')
        ->set('env(DATABASE_PORT)', '5432')
        ->set('env(DATABASE_NAME)', 'symfony')
        ->set('env(DATABASE_USER)', 'symfony_app')
        ->set('env(DATABASE_PASSWORD_FILE)', '%kernel.project_dir%/var/database/postgres-app');
    $database = [
        'driver'         => 'pdo_pgsql',
        'host'           => '%env(DATABASE_HOST)%',
        'port'           => '%env(int:DATABASE_PORT)%',
        'dbname'         => '%env(DATABASE_NAME)%',
        'user'           => '%env(DATABASE_USER)%',
        'charset'        => 'UTF8',
        'server_version' => '17',
        // Account queries bind recovery and authentication material.
        'logging'        => false,
        'profiling'      => false
    ];
    $container->services()->set(DatabasePassword::class)
        ->args(['%env(resolve:DATABASE_PASSWORD_FILE)%'])
        ->tag('doctrine.middleware', ['connection' => 'application'])
        ->tag('doctrine.middleware', ['connection' => 'account_admission']);
    $container->extension('doctrine', [
        'dbal' => ['connections' => ['application' => $database, 'account_admission' => $database]],
        'orm'  => ['entity_managers' => ['default' => ['connection' => 'application']]]
    ]);
    $container->extension('doctrine_migrations', [
        'connection'       => 'application',
        'migrations_paths' => ['App\Migrations' => '%kernel.project_dir%/database/postgresql']
    ]);
};
