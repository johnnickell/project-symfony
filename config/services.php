<?php

declare(strict_types=1);

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $container): void {
    $parameters = $container->parameters();
    $parameters->set('project.application_name', '%env(default:project.application_name.fallback:APP_NAME)%');
    $parameters->set('project.application_name.fallback', 'Fight Symfony Starter');

    $parameters->set('env(ACCOUNT_CSRF_KEY_FILE)', '%path.account_dir%/csrf.key');
    $parameters->set('env(ACCOUNT_AUTH_KEY_FILE)', '%path.account_dir%/auth.key');
    $parameters->set('env(ACCOUNT_SIGNING_KEY_FILE)', '%path.account_dir%/access.key');
    $parameters->set('env(ACCOUNT_PASSWORD_CORPUS)', '%kernel.project_dir%/resources/passwords/common.sha256');
    $parameters->set('env(ACCOUNT_BOOTSTRAP_EMAIL_FILE)', '%path.account_dir%/first-admin');
    $parameters->set('env(ACCOUNT_DELIVERY_KEY_FILE)', '%path.account_dir%/delivery.key');
};
