<?php

declare(strict_types=1);

use App\Application\Account\ManagedAccountPolicy;
use Fight\AccessControl\Application\AccessControl\PasswordResetGrant\Service\PasswordResetRevocationService;
use Fight\AccessControl\Domain\AccessControl\Audit\SystemId;
use Fight\AccessControl\Domain\AccessControl\ManagedPolicy\ManagedPolicy;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $container): void {
    $services = $container->services();
    $services->defaults()->autowire()->autoconfigure();

    $services->set(ManagedAccountPolicy::class);
    $services->set(ManagedPolicy::class)->factory([ManagedAccountPolicy::class, 'definition']);
    // The package factory returns its canonical fixed System identity.
    $services->set(SystemId::class)->factory([SystemId::class, 'generate']);
    $services->set(PasswordResetRevocationService::class);
};
