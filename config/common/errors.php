<?php

declare(strict_types=1);

use App\Adapter\Http\Account\RedactedHttpDiagnostics;
use Fight\Common\Adapter\Http\Error\SafeHttpDiagnostics;
use Fight\Common\Adapter\Http\Error\SafeHttpErrorPolicy;
use Fight\Common\Adapter\Http\Symfony\Controller\SafeErrorController;
use Fight\Common\Adapter\Http\Symfony\EventSubscriber\SafeSymfonyExceptionSubscriber;
use Fight\Common\Adapter\Http\Symfony\EventSubscriber\SymfonyValidationSubscriber;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $container): void {
    $services = $container->services();
    $services->defaults()->autowire()->autoconfigure();
    $services->set(RedactedHttpDiagnostics::class);
    $services->alias(SafeHttpDiagnostics::class, RedactedHttpDiagnostics::class);
    $services->set(SafeHttpErrorPolicy::class);
    $services->set(SafeErrorController::class);
    $services->set(SymfonyValidationSubscriber::class);
    // Handle JSON after the account denial listener and before Symfony logs the original exception.
    $services->set(SafeSymfonyExceptionSubscriber::class)->tag('kernel.event_listener', [
        'event' => 'kernel.exception', 'method' => 'onKernelException', 'priority' => 5
    ]);
};
