<?php

declare(strict_types=1);

use App\Adapter\Console\Account\AccountDeliverySchedule;
use App\Adapter\Console\Account\BootstrapInvitationCommand;
use App\Adapter\Console\Account\BootstrapSuperAdminCommand;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $container): void {
    $services = $container->services();
    $services->defaults()->autowire()->autoconfigure();

    $services->load('App\\Adapter\\Console\\Account\\', '%path.src_dir%/Adapter/Console/Account/')
        ->exclude('%path.src_dir%/Adapter/Console/Account/AccountDeliverySchedule.php')
        ->bind('$configuredOrigin', '%env(default::APP_ORIGIN)%')
        ->bind('$verifiedCheckoutOrigin', '%env(default::APP_VERIFIED_ACCOUNT_ORIGIN)%');
    foreach ([BootstrapSuperAdminCommand::class, BootstrapInvitationCommand::class] as $command) {
        $services->get($command)->arg('$kernelEnvironment', '%kernel.environment%');
    }
    $services->get(BootstrapSuperAdminCommand::class)
        ->arg('$bootstrapEmailFile', '%env(resolve:ACCOUNT_BOOTSTRAP_EMAIL_FILE)%');
};
