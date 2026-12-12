<?php

declare(strict_types=1);

use App\Adapter\Http\Action\Web\HomeProfilerPanelAction;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\closure;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

return static function (ContainerConfigurator $container): void {
    $container->extension('framework', [
        'profiler' => [
            'only_main_requests' => true,
            'dsn'                => 'file:%kernel.cache_dir%/homepage-profiler'
        ]
    ]);
    $container->extension('web_profiler', ['toolbar' => true]);
    $container->services()->set(HomeProfilerPanelAction::class)
        ->arg('$showPanel', closure([service('web_profiler.controller.profiler'), 'panelAction']))
        ->tag('controller.service_arguments');
};
