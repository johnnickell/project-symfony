<?php

declare(strict_types=1);

use App\Adapter\Http\Security\Account\AccountBearerAuthenticator;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $container): void {
    $container->extension('security', [
        // The authenticator supplies the live User; Symfony must not reload it from a session.
        'providers' => ['unused_for_stateless_passport' => ['memory' => null]],
        'firewalls' => [
            'api' => [
                'pattern'               => '^/api(?:/|$)',
                'stateless'             => true,
                'custom_authenticators' => [AccountBearerAuthenticator::class],
            ],
        ],
    ]);
};
