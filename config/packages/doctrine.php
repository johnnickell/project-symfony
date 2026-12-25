<?php

declare(strict_types=1);

use App\Adapter\Persistence\Access\GrantGeneration;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $container): void {
    $container->extension('doctrine', [
        'dbal' => [
            'default_connection' => 'default',
            'connections'        => ['default' => ['url' => 'sqlite:///:memory:']]
        ],
        'orm'  => [
            'auto_mapping' => false,
            'dql'          => [
                'numeric_functions' => ['GRANT_GENERATION' => GrantGeneration::class]
            ],
            'mappings'     => [
                'Access' => [
                    'type'      => 'xml',
                    'dir'       => '%kernel.project_dir%/database/schema',
                    'prefix'    => 'App\Adapter\Persistence\Access',
                    'is_bundle' => false
                ]
            ]
        ]
    ]);
};
