<?php

declare(strict_types=1);

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $container): void {
    $parameters = $container->parameters();

    $parameters->set('path.config_dir', '%kernel.project_dir%/config');
    $parameters->set('path.src_dir', '%kernel.project_dir%/src');
    $parameters->set('path.templates_dir', '%kernel.project_dir%/templates');
    $parameters->set('path.database_dir', '%kernel.project_dir%/database');
    $parameters->set('path.account_dir', '%kernel.project_dir%/var/account');
    $parameters->set('path.storage_dir', '%kernel.project_dir%/var/storage');
};
