<?php

declare(strict_types=1);

use App\Adapter\Http\Responder\Api\V1\Validations\ReadValidationResponder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $container): void {
    $services = $container->services();
    $services->defaults()->autowire()->autoconfigure();
    $services->load('App\\Adapter\\Http\\Responder\\', '../../src/Adapter/Http/Responder/');
    $services->load('App\\Adapter\\Http\\Response\\', '../../src/Adapter/Http/Response/');

    $services->get(ReadValidationResponder::class)->arg('$forms', '%project.account_public_forms%');
};
