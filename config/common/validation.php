<?php

declare(strict_types=1);

use Fight\Common\Adapter\Http\Symfony\EventSubscriber\SymfonyValidationSubscriber;
use Fight\Common\Application\Validation\ValidationService;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $container): void {
    $container->extension('framework', [
        'validation' => [
            'email_validation_mode' => 'html5',
        ],
    ]);

    $services = $container->services();
    $services->set(ValidationService::class);
    // Invoke once inside account admission, after transport bounds and before post-validation rate checks.
    // Do not autoconfigure: both listeners would register at the same Symfony priority.
    $services->set(SymfonyValidationSubscriber::class)->autowire();
};
