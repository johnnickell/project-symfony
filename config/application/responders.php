<?php

declare(strict_types=1);

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $container): void {
    $services = $container->services();
    $services->defaults()->autowire()->autoconfigure();
    $services->load('App\\Adapter\\Http\\Responder\\', '%path.src_dir%/Adapter/Http/Responder/');
    $services->load('App\\Adapter\\Http\\Response\\', '%path.src_dir%/Adapter/Http/Response/');
};
