<?php

declare(strict_types=1);

use App\Adapter\Homepage\HomeAction;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $container): void {
    $parameters = $container->parameters();
    $parameters->set('project.application_name', '%env(default:project.application_name.fallback:APP_NAME)%');
    $parameters->set('project.application_name.fallback', 'Fight Symfony Starter');

    $services = $container->services();
    $services->defaults()->autowire()->autoconfigure();
    $services->load('App\\', '../src/')
        ->exclude([
            '../src/Adapter/Account/',
            '../src/Adapter/DependencyInjection/',
            '../src/Adapter/Kernel.php'
        ]);

    $services->set(HomeAction::class)
        ->arg('$applicationName', '%project.application_name%')
        ->tag('controller.service_arguments');
};
