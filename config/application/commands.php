<?php

declare(strict_types=1);

use App\Adapter\Console\Account\BootstrapInvitationCommand;
use App\Adapter\Console\Account\BootstrapSuperAdminCommand;
use App\Adapter\Console\Account\DeliverAccountCredentialsCommand;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $container): void {
    $services = $container->services();
    $services->defaults()->autowire()->autoconfigure();

    $services->load('App\\Adapter\\Console\\Account\\', '%path.src_dir%/Adapter/Console/Account/')
        ->exclude(['%path.src_dir%/Adapter/Console/Account/{AccountDeliverySchedule,ScanPendingAccountEmail}.php'])
        ->bind('$configuredOrigin', '%env(default::APP_ORIGIN)%')
        ->bind('$verifiedCheckoutOrigin', '%env(default::APP_VERIFIED_ACCOUNT_ORIGIN)%');
    $services->get(DeliverAccountCredentialsCommand::class)
        ->arg('$deploymentOrigin', '%env(default::ACCOUNT_DELIVERY_ORIGIN)%');
    foreach ([BootstrapSuperAdminCommand::class, BootstrapInvitationCommand::class] as $command) {
        $services->get($command)->arg('$kernelEnvironment', '%kernel.environment%');
    }
    $services->get(BootstrapSuperAdminCommand::class)
        ->arg('$bootstrapEmailFile', '%env(resolve:ACCOUNT_BOOTSTRAP_EMAIL_FILE)%');
};
