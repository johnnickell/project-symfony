<?php

declare(strict_types=1);

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $container): void {
    $container->extension('doctrine', [
        'dbal' => [
            'default_connection' => 'default',
            'connections' => ['default' => ['url' => 'sqlite:///:memory:']],
        ],
        'orm' => [
            'auto_mapping' => false,
        ],
    ]);
};
