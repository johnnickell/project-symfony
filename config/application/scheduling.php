<?php

declare(strict_types=1);

use App\Adapter\Console\Account\AccountDeliverySchedule;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Log\Logger;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\Process\Process;

use function Symfony\Component\DependencyInjection\Loader\Configurator\inline_service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

return static function (ContainerConfigurator $container): void {
    $services = $container->services();
    $services->defaults()->autowire()->autoconfigure();

    $services->set(AccountDeliverySchedule::class)->args([
        inline_service(LockInterface::class)
            ->factory([inline_service(LockFactory::class)->args([
                inline_service(FlockStore::class)->args(['%kernel.project_dir%/var/account'])
            ]), 'createLock'])
            ->args(['account-delivery-schedule', null]),
        service('clock'),
        inline_service(Process::class)->args([
            ['php', 'scripts/console.php', '--env=%kernel.environment%', '--no-debug', 'app:account:deliver', '--no-interaction'],
            '%kernel.project_dir%', null, null, null
        ])->call('disableOutput'),
        inline_service(Logger::class)->args(['info', 'php://stderr'])
    ]);
};
