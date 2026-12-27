<?php

declare(strict_types=1);

use App\Adapter\Security\Access\AccountAccessJwt;
use App\Adapter\Security\Access\AccountAuthAttempts;
use App\Adapter\Security\Access\BearerAuthenticationContext;
use App\Adapter\Security\Access\FirewallAccountContext;
use Fight\AccessControl\Application\AccessControl\Authorization\Service\AuthoritativePrincipalResolver;
use Fight\AccessControl\Application\AccessControl\Authorization\Service\CurrentPrincipalProvider;
use Fight\AccessControl\Application\AccessControl\RefreshSession\Service\SessionRevocationService;
use Fight\AccessControl\Application\AccessControl\RefreshSession\SessionLifecycle;
use Fight\AccessControl\Application\AccessControl\User\Authentication\TokenIssuer;
use Fight\AccessControl\Application\AccessControl\User\Authentication\UserAuthentication;
use Fight\AccessControl\Application\AccessControl\User\PasswordManagement;
use Fight\AccessControl\Application\AccessControl\User\Security\AuthenticationTokenPolicy;
use Fight\AccessControl\Application\AccessControl\User\Service\LoginThrottle;
use Fight\AccessControl\Domain\AccessControl\Authorization\AuthenticatedUserPrincipal;
use Fight\AccessControl\Domain\AccessControl\User\PasswordHash;
use Fight\Common\Application\Auth\Security\TokenEncoder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\inline_service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

return static function (ContainerConfigurator $container): void {
    $services = $container->services();
    $services->defaults()->autowire()->autoconfigure();

    $services->alias(LoginThrottle::class, AccountAuthAttempts::class);
    $services->alias(TokenEncoder::class, AccountAccessJwt::class);
    $lifetimes = array_map(static fn (string $duration) => inline_service(DateInterval::class)->args([$duration]), [
        'PT15M', 'P1D', 'P2D', 'P30D', 'P1Y', 'PT5S'
    ]);
    $services->set(AuthenticationTokenPolicy::class)->args($lifetimes);

    $services->set('project.account.current_principal', AuthenticatedUserPrincipal::class)->share(false)
        ->factory([service(FirewallAccountContext::class), 'principal']);
    // The released provider documents this collaborator at composition; never call the resolver directly.
    $services->set(AuthoritativePrincipalResolver::class);
    $services->set('project.account.bearer_provider', CurrentPrincipalProvider::class)->share(false)
        ->arg('$authenticationContextProvider', service(BearerAuthenticationContext::class));
    $services->set('project.account.bearer_principal', AuthenticatedUserPrincipal::class)->share(false)
        ->factory([service('project.account.bearer_provider'), 'getCurrentPrincipal']);

    $services->set(SessionLifecycle::class);
    $services->set(SessionRevocationService::class);
    $services->set(TokenIssuer::class);
    // Generated from discarded random input and cost-matched to passwords set by this installation.
    $dummyPasswordHash = '$argon2id$v=19$m=19456,t=2,p=1$VTd5eDMwT0xaY0ZCbDlqRQ$r5UelWvXqtob7TNPJpxVCDITGCKMHfgH5d7RMYuCsSs';
    foreach ([UserAuthentication::class, PasswordManagement::class] as $consumer) {
        $services->set($consumer)->arg(
            '$dummyPasswordHash',
            inline_service(PasswordHash::class)->factory([PasswordHash::class, 'fromString'])->args([$dummyPasswordHash])
        );
    }
};
