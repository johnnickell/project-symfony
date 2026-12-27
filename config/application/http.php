<?php

declare(strict_types=1);

use App\Adapter\Http\Account\AccountCatalogQueries;
use App\Adapter\Http\Account\AccountInvitationIssuer;
use App\Adapter\Http\Account\AccountInvitationRecovery;
use App\Adapter\Http\Account\SessionAdministration;
use App\Adapter\Http\Account\UserAdministration;
use App\Adapter\Http\Input\Account\AccountAuthInput;
use App\Adapter\Http\Input\Account\NewPasswordPolicy;
use App\Adapter\Http\Input\Account\PublicFormSchemas;
use App\Adapter\Http\Security\Account\AccountAccessJwt;
use App\Adapter\Http\Security\Account\AccountAuthAttempts;
use App\Adapter\Http\Security\Account\AccountBearerAuthenticator;
use App\Adapter\Http\Security\Account\AccountCookies;
use App\Adapter\Http\Security\Account\AccountPermissionVoter;
use App\Adapter\Http\Security\Account\BearerAuthenticationContext;
use App\Adapter\Http\Security\Account\CookieMutationAdmission;
use App\Adapter\Http\Security\Account\FirewallAccountContext;
use App\Adapter\Http\Security\Account\ProtectedAccountAccess;
use App\Adapter\Http\Web\WorkspaceShell;
use App\Adapter\Persistence\Access\DbalAccountAuthAttempts;
use App\Adapter\Persistence\Repository\Access\DoctrineUserRepository;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\Common\Adapter\Auth\Security\JwtEncoder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\closure;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service_closure;

return static function (ContainerConfigurator $container): void {
    $services = $container->services();
    $services->defaults()->autowire()->autoconfigure();

    $services->set(AccountCookies::class);
    $services->set(CookieMutationAdmission::class)->lazy()->args([
        '%env(APP_ORIGIN)%',
        '%env(file:resolve:ACCOUNT_CSRF_KEY_FILE)%'
    ]);

    $services->set(DbalAccountAuthAttempts::class)->args([
        service('doctrine.dbal.account_admission_connection'), service(Clock::class)
    ]);
    $services->set(AccountAuthAttempts::class)->lazy()->args([
        service(DbalAccountAuthAttempts::class), '%env(trim:file:resolve:ACCOUNT_AUTH_KEY_FILE)%'
    ]);
    $services->set(AccountAccessJwt::class)->args([service(JwtEncoder::class), '%env(APP_ORIGIN)%']);
    $services->set(BearerAuthenticationContext::class)->arg('$issuer', '%env(APP_ORIGIN)%');
    $services->set(AccountBearerAuthenticator::class)
        ->arg('$principals', service_closure('project.account.bearer_principal'));
    $services->set(AccountPermissionVoter::class);
    $services->set(FirewallAccountContext::class);
    $services->set(NewPasswordPolicy::class)->args([
        '%env(file:resolve:ACCOUNT_PASSWORD_CORPUS)%',
        '03e2cbdce73b1aac0d667fd2ba18899141c3456b1f7c82be333f39d3e939cc04'
    ]);
    $currentPrincipal = service_closure('project.account.current_principal');
    $services->set(ProtectedAccountAccess::class)->args([$currentPrincipal]);
    $services->set(SessionAdministration::class);
    $services->set(PublicFormSchemas::class)
        ->arg('$directory', '%kernel.project_dir%/'.PublicFormSchemas::DIRECTORY);
    $services->set(AccountAuthInput::class);
    $services->set(AccountCatalogQueries::class);
    $services->set(WorkspaceShell::class);

    $account = service('doctrine.dbal.application_connection');
    foreach ([AccountInvitationIssuer::class, UserAdministration::class] as $service) {
        $services->set($service)->arg('$connection', $account)
            ->arg('$lockUserForWrite', closure([service(DoctrineUserRepository::class), 'lock']));
    }
    $services->get(UserAdministration::class)
        ->arg('$managedSuperAdminRoleId', '%account.managed_super_admin_role_id%');
    $services->set(AccountInvitationRecovery::class)
        ->arg('$lockUserForWrite', closure([service(DoctrineUserRepository::class), 'lock']));
};
