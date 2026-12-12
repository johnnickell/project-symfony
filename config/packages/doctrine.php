<?php

declare(strict_types=1);

use App\Adapter\Persistence\Account\CanonicalEmail;
use App\Adapter\Persistence\Account\GrantGeneration;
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
                'string_functions'  => ['CANONICAL_EMAIL' => CanonicalEmail::class],
                'numeric_functions' => ['GRANT_GENERATION' => GrantGeneration::class]
            ],
            'mappings'     => [
                'Account' => [
                    'type'      => 'xml',
                    'dir'       => '%kernel.project_dir%/database/schema',
                    'prefix'    => 'App\Adapter\Persistence\Account',
                    'is_bundle' => false
                ]
            ]
        ]
    ]);
};
