<?php

declare(strict_types=1);

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $container): void {
    $container->extension('framework', [
        'secret'    => '%env(default::APP_SECRET)%',
        'scheduler' => true,
        'router'    => [
            'resource' => '%path.config_dir%/routes.php',
            'type'     => 'php',
            'utf8'     => true
        ]
    ]);
};
