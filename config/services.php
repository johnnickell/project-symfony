<?php

declare(strict_types=1);

use App\Adapter\Http\Action\Web\HomeAction;
use App\Adapter\Http\Responder\Web\HomeResponder;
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
            '../src/Adapter/Console/',
            '../src/Adapter/DependencyInjection/',
            '../src/Adapter/Http/',
            '../src/Adapter/Mail/',
            '../src/Adapter/Persistence/',
            '../src/Adapter/Kernel.php'
        ]);

    $services->set(HomeResponder::class);
    $services->set(HomeAction::class)
        ->arg('$applicationName', '%project.application_name%')
        ->tag('controller.service_arguments');
};
