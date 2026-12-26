<?php

declare(strict_types=1);

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $container): void {
    $parameters = $container->parameters();
    $parameters->set('project.application_name', '%env(default:project.application_name.fallback:APP_NAME)%');
    $parameters->set('project.application_name.fallback', 'Fight Symfony Starter');

    $parameters->set('env(ACCOUNT_CSRF_KEY_FILE)', '%kernel.project_dir%/var/account/csrf.key');
    $parameters->set('env(ACCOUNT_AUTH_KEY_FILE)', '%kernel.project_dir%/var/account/auth.key');
    $parameters->set('env(ACCOUNT_SIGNING_KEY_FILE)', '%kernel.project_dir%/var/account/access.key');
    $parameters->set('env(ACCOUNT_PASSWORD_CORPUS)', '%kernel.project_dir%/resources/passwords/common.sha256');
    $parameters->set('env(ACCOUNT_BOOTSTRAP_EMAIL_FILE)', '%kernel.project_dir%/var/account/first-admin');
    $parameters->set('env(ACCOUNT_DELIVERY_KEY_FILE)', '%kernel.project_dir%/var/account/delivery.key');
};
