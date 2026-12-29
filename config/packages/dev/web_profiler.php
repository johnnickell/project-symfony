<?php

declare(strict_types=1);

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $container): void {
    $container->extension('framework', [
        'profiler' => [
            'only_main_requests' => true,
            'dsn'                => 'file:%kernel.cache_dir%/homepage-profiler'
        ]
    ]);
    $container->extension('web_profiler', ['toolbar' => true]);
};
