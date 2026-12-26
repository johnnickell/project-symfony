<?php

declare(strict_types=1);

use App\Adapter\Http\Action\Api\V1\Auth\ActivateInvitationAction;
use App\Adapter\Http\Action\Api\V1\Auth\Password\ChangePasswordAction;
use App\Adapter\Http\Action\Api\V1\Auth\PasswordReset\CompletePasswordResetAction;
use App\Adapter\Http\Action\Api\V1\Auth\PasswordReset\RequestPasswordResetAction;
use App\Adapter\Http\Action\Api\V1\Me\GetCurrentUserAction;
use App\Adapter\Http\Action\Web\HomeProfilerPanelAction;
use App\Adapter\Http\Input\Account\NewPasswordPolicy;
use App\Adapter\Http\Input\Account\PublicFormSchemas;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\closure;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service_closure;

return static function (ContainerConfigurator $container, ContainerBuilder $builder): void {
    $services = $container->services();
    $services->defaults()->autowire()->autoconfigure();

    $services->load('App\\Adapter\\Http\\Action\\Api\\', '../../src/Adapter/Http/Action/Api/')
        ->tag('controller.service_arguments');
    $actions = array_filter(
        array_keys($builder->findTaggedServiceIds('controller.service_arguments')),
        static fn (string $id): bool => str_starts_with($id, 'App\\Adapter\\Http\\Action\\Api\\V1\\')
    );
    $container->parameters()->set('project.account_public_forms', PublicFormSchemas::fromActions($actions));

    $services->load('App\\Adapter\\Http\\Action\\Web\\', '../../src/Adapter/Http/Action/Web/')
        ->exclude('../../src/Adapter/Http/Action/Web/HomeProfilerPanelAction.php')
        ->bind('$applicationName', '%project.application_name%')
        ->tag('controller.service_arguments');

    foreach ([ActivateInvitationAction::class, CompletePasswordResetAction::class, ChangePasswordAction::class] as $action) {
        $services->get($action)->arg('$policy', service_closure(NewPasswordPolicy::class));
    }
    $currentPrincipal = service_closure('project.account.current_principal');
    $services->get(ChangePasswordAction::class)->arg('$principals', $currentPrincipal);
    $services->get(GetCurrentUserAction::class)->arg('$principals', $currentPrincipal);
    $services->get(RequestPasswordResetAction::class)
        ->arg('$monotonicNanoseconds', closure('hrtime'))
        ->arg('$waitMicroseconds', closure('usleep'));

    if ($container->env() === 'dev') {
        $services->set(HomeProfilerPanelAction::class)
            ->arg('$showPanel', closure([service('web_profiler.controller.profiler'), 'panelAction']))
            ->tag('controller.service_arguments');
    }
};
