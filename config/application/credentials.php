<?php

declare(strict_types=1);

use App\Adapter\Account\AccountClock;
use App\Adapter\Account\Credential\RandomActivationCredentialGenerator;
use App\Adapter\Account\Credential\RandomPasswordResetCredentialGenerator;
use App\Adapter\Account\Credential\SodiumDeliveryCipher;
use App\Adapter\Account\RandomRefreshCredentialGenerator;
use App\Adapter\Mail\Account\MailpitCredentialDelivery;
use Fight\AccessControl\Application\AccessControl\ActivationGrant\Service\ActivationCredentialGenerator;
use Fight\AccessControl\Application\AccessControl\ActivationGrant\Service\InvitationDeliveryCipher;
use Fight\AccessControl\Application\AccessControl\CredentialDelivery\Service\CredentialDeliveryProvider;
use Fight\AccessControl\Application\AccessControl\PasswordResetGrant\Service\PasswordResetCredentialGenerator;
use Fight\AccessControl\Application\AccessControl\PasswordResetGrant\Service\PasswordResetDeliveryCipher;
use Fight\AccessControl\Application\AccessControl\RefreshSession\Service\RefreshCredentialGenerator;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationGrantRepository;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\PasswordResetGrantRepository;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mailer\Transport\TransportInterface;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service_closure;

return static function (ContainerConfigurator $container): void {
    $services = $container->services();
    $services->defaults()->autowire()->autoconfigure();

    $deliveryKey = '%env(trim:file:resolve:ACCOUNT_DELIVERY_KEY_FILE)%';
    $services->set('project.account.invitation_cipher', SodiumDeliveryCipher::class)
        ->args([$deliveryKey, 'activation']);
    $services->alias(InvitationDeliveryCipher::class, 'project.account.invitation_cipher');
    $services->set('project.account.reset_cipher', SodiumDeliveryCipher::class)->args([$deliveryKey, 'password_reset']);
    $services->alias(PasswordResetDeliveryCipher::class, 'project.account.reset_cipher');

    // Account capture cannot inherit an external application's mail transport or an environment DSN.
    $services->set('project.account.capture_transport', TransportInterface::class)
        ->share(false)
        ->factory([Transport::class, 'fromDsn'])
        ->args(['smtp://mailpit:1025?auto_tls=false']);
    $services->set(MailpitCredentialDelivery::class)->args([
        service_closure('project.account.capture_transport'),
        service(ActivationGrantRepository::class),
        service(PasswordResetGrantRepository::class),
        '%env(APP_ORIGIN)%'
    ]);
    $services->alias(CredentialDeliveryProvider::class, MailpitCredentialDelivery::class);

    $services->set(RandomRefreshCredentialGenerator::class);
    $services->alias(RefreshCredentialGenerator::class, RandomRefreshCredentialGenerator::class);
    $services->set(AccountClock::class);
    $services->alias(Clock::class, AccountClock::class);
    $services->set(RandomActivationCredentialGenerator::class);
    $services->alias(ActivationCredentialGenerator::class, RandomActivationCredentialGenerator::class);
    $services->set(RandomPasswordResetCredentialGenerator::class);
    $services->alias(PasswordResetCredentialGenerator::class, RandomPasswordResetCredentialGenerator::class);
};
