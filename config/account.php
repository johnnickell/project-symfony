<?php

declare(strict_types=1);

use App\Adapter\Account\AccountClock;
use App\Adapter\Account\Credential\RandomActivationCredentialGenerator;
use App\Adapter\Account\Credential\RandomPasswordResetCredentialGenerator;
use App\Adapter\Account\Credential\SodiumDeliveryCipher;
use App\Adapter\Account\RandomRefreshCredentialGenerator;
use App\Adapter\Console\Account\AccountDeliverySchedule;
use App\Adapter\Console\Account\BootstrapInvitationCommand;
use App\Adapter\Console\Account\BootstrapSuperAdminCommand;
use App\Adapter\Console\Account\DeliverAccountCredentialsCommand;
use App\Adapter\Http\Account\AccountAdministrationCommit;
use App\Adapter\Http\Account\AccountCatalogQueries;
use App\Adapter\Http\Account\AccountInvitationIssuer;
use App\Adapter\Http\Account\AccountInvitationRecovery;
use App\Adapter\Http\Account\SessionAdministration;
use App\Adapter\Http\Account\UserAdministration;
use App\Adapter\Http\Action\Api\Auth\AccountValidationAction;
use App\Adapter\Http\Action\Api\Invitation\ActivateInvitationAction;
use App\Adapter\Http\Action\Api\Auth\ChangePasswordAction;
use App\Adapter\Http\Action\Api\Auth\CompletePasswordResetAction;
use App\Adapter\Http\Action\Api\Auth\CsrfBootstrapAction;
use App\Adapter\Http\Action\Api\User\CurrentPrincipalAction;
use App\Adapter\Http\Action\Api\Invitation\RetryInvitationAction;
use App\Adapter\Http\Action\Api\Invitation\ResendInvitationAction;
use App\Adapter\Http\Action\Api\Invitation\CorrectInvitationEmailAction;
use App\Adapter\Http\Action\Api\Invitation\IssueInvitationAction;
use App\Adapter\Http\Action\Api\Auth\LoginAction;
use App\Adapter\Http\Action\Api\Auth\LogoutAction;
use App\Adapter\Http\Action\Api\Permission\ListPermissionsAction;
use App\Adapter\Http\Action\Api\Permission\ReadPermissionAction;
use App\Adapter\Http\Action\Api\Invitation\ReadInvitationStatusAction;
use App\Adapter\Http\Action\Api\Role\ReadRoleMembershipAction;
use App\Adapter\Http\Action\Api\Auth\RefreshAction;
use App\Adapter\Http\Action\Api\Auth\RequestPasswordResetAction;
use App\Adapter\Http\Action\Api\Role\CreateCustomRoleAction;
use App\Adapter\Http\Action\Api\Role\RenameCustomRoleAction;
use App\Adapter\Http\Action\Api\Role\RemoveCustomRoleAction;
use App\Adapter\Http\Action\Api\Role\GrantCustomRolePermissionAction;
use App\Adapter\Http\Action\Api\Role\RevokeCustomRolePermissionAction;
use App\Adapter\Http\Action\Api\Role\ListRolesAction;
use App\Adapter\Http\Action\Api\Role\ReadRoleAction;
use App\Adapter\Http\Action\Api\Session\ListOwnSessionsAction;
use App\Adapter\Http\Action\Api\Session\ListUserSessionsAction;
use App\Adapter\Http\Action\Api\Session\RevokeOwnSessionAction;
use App\Adapter\Http\Action\Api\Session\RevokeUserSessionAction;
use App\Adapter\Http\Action\Api\User\AssignUserRoleAction;
use App\Adapter\Http\Action\Api\User\DisableUserAction;
use App\Adapter\Http\Action\Api\User\EnableUserAction;
use App\Adapter\Http\Action\Api\User\ListUsersAction;
use App\Adapter\Http\Action\Api\User\ReadUserAction;
use App\Adapter\Http\Action\Api\User\RemoveUserRoleAction;
use App\Adapter\Http\Action\Api\User\RestoreUserAction;
use App\Adapter\Http\Input\Account\AccountAuthInput;
use App\Adapter\Http\Input\Account\NewPasswordPolicy;
use App\Adapter\Http\Response\AccountCatalogResponse;
use App\Adapter\Http\Responder\Api\Auth\LoginResponder;
use App\Adapter\Http\Responder\Api\Auth\LogoutResponder;
use App\Adapter\Http\Responder\Api\Auth\RefreshResponder;
use App\Adapter\Http\Responder\Api\Invitation\ActivateInvitationResponder;
use App\Adapter\Http\Responder\Api\Auth\CompletePasswordResetResponder;
use App\Adapter\Http\Responder\Api\Auth\ChangePasswordResponder;
use App\Adapter\Http\Responder\Api\Auth\RequestPasswordResetResponder;
use App\Adapter\Http\Response\SessionPageResponse;
use App\Adapter\Http\Responder\Api\Auth\AccountValidationResponder;
use App\Adapter\Http\Responder\Api\Auth\CsrfBootstrapResponder;
use App\Adapter\Http\Responder\Api\User\CurrentPrincipalResponder;
use App\Adapter\Http\Responder\Api\Invitation\RetryInvitationResponder;
use App\Adapter\Http\Responder\Api\Invitation\ResendInvitationResponder;
use App\Adapter\Http\Responder\Api\Invitation\CorrectInvitationEmailResponder;
use App\Adapter\Http\Responder\Api\Invitation\InvitationStatusResponder;
use App\Adapter\Http\Responder\Api\Invitation\IssueInvitationResponder;
use App\Adapter\Http\Responder\Api\Permission\ListPermissionsResponder;
use App\Adapter\Http\Responder\Api\Permission\ReadPermissionResponder;
use App\Adapter\Http\Responder\Api\Role\CreateCustomRoleResponder;
use App\Adapter\Http\Responder\Api\Role\RenameCustomRoleResponder;
use App\Adapter\Http\Responder\Api\Role\RemoveCustomRoleResponder;
use App\Adapter\Http\Responder\Api\Role\GrantCustomRolePermissionResponder;
use App\Adapter\Http\Responder\Api\Role\RevokeCustomRolePermissionResponder;
use App\Adapter\Http\Responder\Api\Role\ListRolesResponder;
use App\Adapter\Http\Responder\Api\Role\ReadRoleMembershipResponder;
use App\Adapter\Http\Responder\Api\Role\ReadRoleResponder;
use App\Adapter\Http\Responder\Api\Session\ListOwnSessionsResponder;
use App\Adapter\Http\Responder\Api\Session\ListUserSessionsResponder;
use App\Adapter\Http\Responder\Api\Session\RevokeOwnSessionResponder;
use App\Adapter\Http\Responder\Api\Session\RevokeUserSessionResponder;
use App\Adapter\Http\Response\AccountResponse;
use App\Adapter\Http\Responder\Api\User\AssignUserRoleResponder;
use App\Adapter\Http\Responder\Api\User\DisableUserResponder;
use App\Adapter\Http\Responder\Api\User\EnableUserResponder;
use App\Adapter\Http\Responder\Api\User\ListUsersResponder;
use App\Adapter\Http\Responder\Api\User\ReadUserResponder;
use App\Adapter\Http\Responder\Api\User\RemoveUserRoleResponder;
use App\Adapter\Http\Responder\Api\User\RestoreUserResponder;
use App\Adapter\Http\Security\Account\AccountAccessJwt;
use App\Adapter\Http\Security\Account\AccountAuthAttempts;
use App\Adapter\Http\Security\Account\AccountBearerAuthenticator;
use App\Adapter\Http\Security\Account\AccountCookies;
use App\Adapter\Http\Security\Account\AccountPermissionVoter;
use App\Adapter\Http\Security\Account\BearerAuthenticationContext;
use App\Adapter\Http\Security\Account\CookieMutationAdmission;
use App\Adapter\Http\Security\Account\FirewallAccountContext;
use App\Adapter\Http\Security\Account\ProtectedAccountAccess;
use App\Adapter\Mail\Account\MailpitCredentialDelivery;
use App\Adapter\Persistence\Access\DbalAccountAuthAttempts;
use App\Adapter\Persistence\Repository\Access\DbalBootstrapEvidenceRepository;
use App\Adapter\Persistence\Access\DoctrineUnitOfWork;
use App\Adapter\Persistence\Access\GuardedAccountCommit;
use App\Adapter\Persistence\Repository\Access\DoctrineActivationGrantRepository;
use App\Adapter\Persistence\Repository\Access\DbalAuditEvidenceRepository;
use App\Adapter\Persistence\Repository\Access\DoctrinePasswordResetGrantRepository;
use App\Adapter\Persistence\Repository\Access\DoctrinePermissionRepository;
use App\Adapter\Persistence\Repository\Access\DoctrineRefreshSessionRepository;
use App\Adapter\Persistence\Repository\Access\DoctrineRoleRepository;
use App\Adapter\Persistence\Repository\Access\DoctrineUserRepository;
use App\Application\Account\ManagedAccountPolicy;
use Fight\AccessControl\Application\AccessControl\ActivationGrant\CommandHandler\DeliverUserInvitationHandler;
use Fight\AccessControl\Application\AccessControl\ActivationGrant\CommandHandler\ExpireInvitationDeliveryHandler;
use Fight\AccessControl\Application\AccessControl\ActivationGrant\CommandHandler\ResendInvitationDeliveryHandler;
use Fight\AccessControl\Application\AccessControl\ActivationGrant\CommandHandler\RetryInvitationDeliveryHandler;
use Fight\AccessControl\Application\AccessControl\ActivationGrant\QueryHandler\FindInvitationDeliveryStatusHandler;
use Fight\AccessControl\Application\AccessControl\ActivationGrant\Service\ActivationCredentialGenerator;
use Fight\AccessControl\Application\AccessControl\ActivationGrant\Service\InvitationDeliveryCipher;
use Fight\AccessControl\Application\AccessControl\Authorization\Service\AuthenticationContextProvider;
use Fight\AccessControl\Application\AccessControl\Authorization\Service\AuthoritativePrincipalResolver;
use Fight\AccessControl\Application\AccessControl\Authorization\Service\CurrentPrincipalProvider;
use Fight\AccessControl\Application\AccessControl\Bootstrap\CommandHandler\BootstrapSuperAdminHandler;
use Fight\AccessControl\Application\AccessControl\CredentialDelivery\Service\CredentialDeliveryProvider;
use Fight\AccessControl\Application\AccessControl\PasswordResetGrant\CommandHandler\DeliverPasswordResetHandler;
use Fight\AccessControl\Application\AccessControl\PasswordResetGrant\CommandHandler\ExpirePasswordResetDeliveryHandler;
use Fight\AccessControl\Application\AccessControl\PasswordResetGrant\CommandHandler\RequestPasswordResetHandler;
use Fight\AccessControl\Application\AccessControl\PasswordResetGrant\Service\PasswordResetCredentialGenerator;
use Fight\AccessControl\Application\AccessControl\PasswordResetGrant\Service\PasswordResetDeliveryCipher;
use Fight\AccessControl\Application\AccessControl\PasswordResetGrant\Service\PasswordResetRevocationService;
use Fight\AccessControl\Application\AccessControl\Permission\QueryHandler\GetPermissionByIdHandler;
use Fight\AccessControl\Application\AccessControl\Permission\QueryHandler\ListPermissionsHandler;
use Fight\AccessControl\Application\AccessControl\RefreshSession\CommandHandler\RevokeSessionHandler;
use Fight\AccessControl\Application\AccessControl\RefreshSession\QueryHandler\ListActiveSessionsHandler;
use Fight\AccessControl\Application\AccessControl\RefreshSession\Service\RefreshCredentialGenerator;
use Fight\AccessControl\Application\AccessControl\RefreshSession\Service\SessionRevocationService;
use Fight\AccessControl\Application\AccessControl\RefreshSession\SessionLifecycle;
use Fight\AccessControl\Application\AccessControl\Role\CommandHandler\CreateCustomRoleHandler;
use Fight\AccessControl\Application\AccessControl\Role\CommandHandler\GrantPermissionToCustomRoleHandler;
use Fight\AccessControl\Application\AccessControl\Role\CommandHandler\RemoveCustomRoleHandler;
use Fight\AccessControl\Application\AccessControl\Role\CommandHandler\RenameCustomRoleHandler;
use Fight\AccessControl\Application\AccessControl\Role\CommandHandler\RevokePermissionFromCustomRoleHandler;
use Fight\AccessControl\Application\AccessControl\Role\QueryHandler\GetRoleByIdHandler;
use Fight\AccessControl\Application\AccessControl\Role\QueryHandler\ListRolesHandler;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\AccessControl\Application\AccessControl\User\Authentication\TokenIssuer;
use Fight\AccessControl\Application\AccessControl\User\Authentication\UserAuthentication;
use Fight\AccessControl\Application\AccessControl\User\CommandHandler\AssignRoleToUserHandler;
use Fight\AccessControl\Application\AccessControl\User\CommandHandler\CorrectPendingInvitationHandler;
use Fight\AccessControl\Application\AccessControl\User\CommandHandler\DisableUserHandler;
use Fight\AccessControl\Application\AccessControl\User\CommandHandler\EnableUserHandler;
use Fight\AccessControl\Application\AccessControl\User\CommandHandler\InvitePendingUserHandler;
use Fight\AccessControl\Application\AccessControl\User\CommandHandler\RemoveRoleFromUserHandler;
use Fight\AccessControl\Application\AccessControl\User\CommandHandler\RestoreUserHandler;
use Fight\AccessControl\Application\AccessControl\User\PasswordManagement;
use Fight\AccessControl\Application\AccessControl\User\QueryHandler\GetUserByIdHandler;
use Fight\AccessControl\Application\AccessControl\User\QueryHandler\ListUsersHandler;
use Fight\AccessControl\Application\AccessControl\User\Security\AuthenticationTokenPolicy;
use Fight\AccessControl\Application\AccessControl\User\Service\LoginThrottle;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationGrantRepository;
use Fight\AccessControl\Domain\AccessControl\Audit\AuditEvidenceRepository;
use Fight\AccessControl\Domain\AccessControl\Audit\SystemId;
use Fight\AccessControl\Domain\AccessControl\Authorization\AuthenticatedUserPrincipal;
use Fight\AccessControl\Domain\AccessControl\Bootstrap\BootstrapEvidenceRepository;
use Fight\AccessControl\Domain\AccessControl\ManagedPolicy\ManagedPolicy;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\PasswordResetGrantRepository;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionRepository;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionRepository;
use Fight\AccessControl\Domain\AccessControl\Role\Role;
use Fight\AccessControl\Domain\AccessControl\Role\RoleId;
use Fight\AccessControl\Domain\AccessControl\Role\RoleRepository;
use Fight\AccessControl\Domain\AccessControl\User\PasswordHash;
use Fight\AccessControl\Domain\AccessControl\User\UserRepository;
use Fight\Common\Adapter\Auth\Security\JwtDecoder;
use Fight\Common\Adapter\Auth\Security\JwtEncoder;
use Fight\Common\Adapter\Auth\Security\PhpPasswordHasher;
use Fight\Common\Adapter\Auth\Security\PhpPasswordValidator;
use Fight\Common\Adapter\Http\Error\SafeHttpErrorPolicy;
use Fight\Common\Adapter\Http\Symfony\EventSubscriber\SymfonyValidationSubscriber;
use Fight\Common\Application\Auth\Security\PasswordHasher;
use Fight\Common\Application\Auth\Security\PasswordValidator;
use Fight\Common\Application\Auth\Security\TokenDecoder;
use Fight\Common\Application\Auth\Security\TokenEncoder;
use Fight\Common\Application\Repository\TransactionalUnitOfWork;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Log\Logger;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Process\Process;
use function Symfony\Component\DependencyInjection\Loader\Configurator\closure;
use function Symfony\Component\DependencyInjection\Loader\Configurator\inline_service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service_closure;


return static function (ContainerConfigurator $container): void {
    $container->extension('framework', ['scheduler' => true]);
    $container->parameters()->set('env(ACCOUNT_CSRF_KEY_FILE)', '%kernel.project_dir%/var/account/csrf.key');
    $services = $container->services();
    // Account Actions validate the admitted original input themselves, after authorization.
    $services->remove(SymfonyValidationSubscriber::class);
    $services->set(AccountCookies::class);
    $services->set(CsrfBootstrapResponder::class);
    $services->set(CsrfBootstrapAction::class)->autowire()->tag('controller.service_arguments');
    $services->set(CookieMutationAdmission::class)->lazy()->args([
        '%env(APP_ORIGIN)%',
        '%env(file:resolve:ACCOUNT_CSRF_KEY_FILE)%'
    ]);

    $container->parameters()->set('env(ACCOUNT_AUTH_KEY_FILE)', '%kernel.project_dir%/var/account/auth.key');
    $container->parameters()->set('env(ACCOUNT_SIGNING_KEY_FILE)', '%kernel.project_dir%/var/account/access.key');
    $services->set(DbalAccountAuthAttempts::class)->args([
        service('doctrine.dbal.account_admission_connection'), service(Clock::class)
    ]);
    $services->set(AccountAuthAttempts::class)->lazy()->args([
        service(DbalAccountAuthAttempts::class), '%env(trim:file:resolve:ACCOUNT_AUTH_KEY_FILE)%'
    ]);
    $services->alias(LoginThrottle::class, AccountAuthAttempts::class);
    $signingKey = '%env(trim:file:resolve:ACCOUNT_SIGNING_KEY_FILE)%';
    $services->set(JwtEncoder::class)->args([$signingKey]);
    $services->set(JwtDecoder::class)->args([$signingKey]);
    $services->set(AccountAccessJwt::class)->args([service(JwtEncoder::class), '%env(APP_ORIGIN)%']);
    $services->alias(TokenEncoder::class, AccountAccessJwt::class);
    $services->alias(TokenDecoder::class, JwtDecoder::class);
    $services->set(BearerAuthenticationContext::class)->autowire()->arg('$issuer', '%env(APP_ORIGIN)%');
    $services->set(AccountBearerAuthenticator::class)->autowire()->autoconfigure()
        ->arg('$principals', service_closure('project.account.bearer_principal'));
    $services->set(AccountPermissionVoter::class)->autowire()->autoconfigure();
    $services->set(FirewallAccountContext::class)->autowire();
    $passwordOptions = ['memory_cost' => 19456, 'time_cost' => 2, 'threads' => 1];
    $services->set(PhpPasswordHasher::class)->args([PASSWORD_ARGON2ID, $passwordOptions]);
    $services->set(PhpPasswordValidator::class)->args([PASSWORD_ARGON2ID, $passwordOptions]);
    $services->alias(PasswordHasher::class, PhpPasswordHasher::class);
    $services->alias(PasswordValidator::class, PhpPasswordValidator::class);
    // Generated from discarded random input and cost-matched to passwords set by this installation.
    $services->set(PasswordHash::class)->factory([PasswordHash::class, 'fromString'])->args([
        '$argon2id$v=19$m=19456,t=2,p=1$VTd5eDMwT0xaY0ZCbDlqRQ$r5UelWvXqtob7TNPJpxVCDITGCKMHfgH5d7RMYuCsSs'
    ]);
    $services->set(RandomRefreshCredentialGenerator::class);
    $services->alias(RefreshCredentialGenerator::class, RandomRefreshCredentialGenerator::class);
    $lifetimes = array_map(static fn (string $duration) => inline_service(DateInterval::class)->args([$duration]), [
        'PT15M', 'P1D', 'P2D', 'P30D', 'P1Y', 'PT5S'
    ]);
    $services->set(AuthenticationTokenPolicy::class)->args($lifetimes);
    $services->set(SafeHttpErrorPolicy::class)->args([true]);
    $services->set(AccountValidationResponder::class);
    $accountActions = [LoginAction::class, RefreshAction::class, LogoutAction::class, AccountValidationAction::class];
    foreach ($accountActions as $action) {
        $services->set($action)->autowire()->tag('controller.service_arguments');
    }

    $container->parameters()->set(
        'env(ACCOUNT_PASSWORD_CORPUS)',
        '%kernel.project_dir%/resources/passwords/common.sha256'
    );
    $services->set(NewPasswordPolicy::class)->args([
        '%env(file:resolve:ACCOUNT_PASSWORD_CORPUS)%',
        '03e2cbdce73b1aac0d667fd2ba18899141c3456b1f7c82be333f39d3e939cc04'
    ]);
    $passwordActions = [
        ActivateInvitationAction::class, CompletePasswordResetAction::class, ChangePasswordAction::class
    ];
    foreach ($passwordActions as $action) {
        $services->set($action)->autowire()->tag('controller.service_arguments')
            ->arg('$policy', service_closure(NewPasswordPolicy::class));
    }
    $services->set('project.account.current_principal', AuthenticatedUserPrincipal::class)->share(false)
        ->factory([service(FirewallAccountContext::class), 'principal']);
    $currentPrincipal = service_closure('project.account.current_principal');
    $services->get(ChangePasswordAction::class)->arg('$principals', $currentPrincipal);
    $services->set(ProtectedAccountAccess::class)->args([$currentPrincipal]);
    $services->set('project.account.fresh_access', ProtectedAccountAccess::class)
        ->args([service_closure('project.account.fresh_principal')]);
    $services->set(SessionPageResponse::class);
    $services->set(InvitationStatusResponder::class);
    $services->set(AccountInvitationRecovery::class)->autowire();
    $services->set(IssueInvitationResponder::class)->autowire();
    foreach ([
        LoginResponder::class, LogoutResponder::class, RefreshResponder::class, ActivateInvitationResponder::class,
        CompletePasswordResetResponder::class, RequestPasswordResetResponder::class, ChangePasswordResponder::class,
        ReadRoleMembershipResponder::class, ListUsersResponder::class, ReadUserResponder::class, ListRolesResponder::class, ReadRoleResponder::class,
        ListPermissionsResponder::class, ReadPermissionResponder::class,
        AssignUserRoleResponder::class, RemoveUserRoleResponder::class,
        DisableUserResponder::class, EnableUserResponder::class, RestoreUserResponder::class,
        ListOwnSessionsResponder::class, ListUserSessionsResponder::class,
        RevokeOwnSessionResponder::class, RevokeUserSessionResponder::class,
        CreateCustomRoleResponder::class, RenameCustomRoleResponder::class, RemoveCustomRoleResponder::class,
        GrantCustomRolePermissionResponder::class, RevokeCustomRolePermissionResponder::class,
        RetryInvitationResponder::class, ResendInvitationResponder::class, CorrectInvitationEmailResponder::class
    ] as $responder) {
        $services->set($responder)->autowire();
    }
    $protectedActions = [
        ListOwnSessionsAction::class, ListUserSessionsAction::class,
        RevokeOwnSessionAction::class, RevokeUserSessionAction::class,
        IssueInvitationAction::class, ReadInvitationStatusAction::class,
        RetryInvitationAction::class, ResendInvitationAction::class, CorrectInvitationEmailAction::class,
        ListUsersAction::class, ReadUserAction::class, ListRolesAction::class, ReadRoleAction::class,
        ListPermissionsAction::class, ReadPermissionAction::class, ReadRoleMembershipAction::class,
        AssignUserRoleAction::class, RemoveUserRoleAction::class,
        DisableUserAction::class, EnableUserAction::class, RestoreUserAction::class,
        CreateCustomRoleAction::class, RenameCustomRoleAction::class, RemoveCustomRoleAction::class,
        GrantCustomRolePermissionAction::class, RevokeCustomRolePermissionAction::class
    ];
    foreach ($protectedActions as $action) {
        $services->set($action)->autowire()->tag('controller.service_arguments');
    }
    $sessionHandlers = [
        ListActiveSessionsHandler::class => 'READ_SESSIONS', RevokeSessionHandler::class => 'DELETE_SESSIONS'
    ];
    foreach ($sessionHandlers as $handler => $permission) {
        $services->set($handler)->autowire()->autoconfigure()->arg(
            '$sessionAdministrationAuthorization',
            inline_service(SessionAdministration::class)->args([
                service('project.account.fresh_access'), service(UserRepository::class), service(RoleRepository::class),
                service(PermissionRepository::class), $permission
            ])
        );
    }
    $services->get(RevokeSessionHandler::class)->arg('$unitOfWork', service(GuardedAccountCommit::class));
    $services->set(RequestPasswordResetAction::class)->autowire()->tag('controller.service_arguments')
        ->arg('$monotonicNanoseconds', closure('hrtime'))
        ->arg('$waitMicroseconds', closure('usleep'));

    $services->set(CurrentPrincipalAction::class)->autowire()->tag('controller.service_arguments')
        ->arg('$principals', $currentPrincipal);
    $services->set('project.account.fresh_principal', AuthenticatedUserPrincipal::class)->share(false)
        ->factory([service(CurrentPrincipalProvider::class), 'getCurrentPrincipal']);
    // The released provider documents this collaborator at composition; never call the resolver directly.
    $services->set(AuthoritativePrincipalResolver::class)->autowire();
    $services->set(CurrentPrincipalProvider::class)->autowire()->share(false);
    $services->set('project.account.bearer_provider', CurrentPrincipalProvider::class)->autowire()->share(false)
        ->arg('$authenticationContextProvider', service(BearerAuthenticationContext::class));
    $services->set('project.account.bearer_principal', AuthenticatedUserPrincipal::class)->share(false)
        ->factory([service('project.account.bearer_provider'), 'getCurrentPrincipal']);
    $services->alias(AuthenticationContextProvider::class, FirewallAccountContext::class);

    $account = service('doctrine.dbal.application_connection');
    $manager = service('doctrine.orm.default_entity_manager');
    $services->set(DoctrineUnitOfWork::class)->args([$manager]);
    $services->alias(TransactionalUnitOfWork::class, DoctrineUnitOfWork::class);
    $services->set(GuardedAccountCommit::class)->autowire();
    foreach ([AccountInvitationIssuer::class, AccountAdministrationCommit::class] as $authority) {
        $services->set($authority)->autowire()->arg('$connection', $account)
            ->arg('$lockUserForWrite', closure([service(DoctrineUserRepository::class), 'lock']))
            ->arg('$lockRefreshSessionForWrite', closure([service(DoctrineRefreshSessionRepository::class), 'lock']))
            ->arg('$protectedAccountAccess', service('project.account.fresh_access'));
    }
    $services->set(UserAdministration::class)->autowire()->arg('$connection', $account)
        ->arg('$access', service('project.account.fresh_access'));
    $guardedHandlers = [
        InvitePendingUserHandler::class, AssignRoleToUserHandler::class, RemoveRoleFromUserHandler::class,
        DisableUserHandler::class, EnableUserHandler::class, RestoreUserHandler::class,
        CreateCustomRoleHandler::class, RenameCustomRoleHandler::class, RemoveCustomRoleHandler::class,
        GrantPermissionToCustomRoleHandler::class, RevokePermissionFromCustomRoleHandler::class,
        CorrectPendingInvitationHandler::class, RetryInvitationDeliveryHandler::class,
        ResendInvitationDeliveryHandler::class
    ];
    foreach ($guardedHandlers as $handler) {
        $services->set($handler)->autowire()->autoconfigure()->arg('$unitOfWork', service(GuardedAccountCommit::class));
    }
    $services->set(DbalAuditEvidenceRepository::class)->args([$account]);
    $services->alias(AuditEvidenceRepository::class, DbalAuditEvidenceRepository::class);
    $services->set(DoctrineRefreshSessionRepository::class)->args([$account, $manager]);
    $services->alias(RefreshSessionRepository::class, DoctrineRefreshSessionRepository::class);
    $services->set(DoctrinePermissionRepository::class)->args([$account, $manager]);
    $services->alias(PermissionRepository::class, DoctrinePermissionRepository::class);
    $services->set(DoctrineRoleRepository::class)->args([
        $account, service(DoctrinePermissionRepository::class), $manager
    ]);
    $services->alias(RoleRepository::class, DoctrineRoleRepository::class);
    $services->set(DoctrineActivationGrantRepository::class)->args([$manager]);
    $services->alias(ActivationGrantRepository::class, DoctrineActivationGrantRepository::class);
    $services->set(DoctrinePasswordResetGrantRepository::class)->args([$manager]);
    $services->alias(PasswordResetGrantRepository::class, DoctrinePasswordResetGrantRepository::class);
    $services->set(PasswordResetRevocationService::class)->args([service(PasswordResetGrantRepository::class)]);
    $services->set(DoctrineUserRepository::class)->args([
        $account,
        service(DoctrineRefreshSessionRepository::class),
        service(RoleRepository::class),
        service(PasswordResetRevocationService::class),
        $manager
    ]);
    $services->alias(UserRepository::class, DoctrineUserRepository::class);

    $services->set(ManagedPolicy::class)->factory([ManagedAccountPolicy::class, 'definition']);
    // The package factory returns its canonical fixed System identity.
    $services->set(SystemId::class)->factory([SystemId::class, 'generate']);
    $services->set(DbalBootstrapEvidenceRepository::class)->args([
        $account,
        inline_service(RoleId::class)->factory([RoleId::class, 'fromString'])
            ->args([ManagedAccountPolicy::ROLE_IDS[Role::SUPER_ADMIN_NAME]])
    ]);
    $services->alias(BootstrapEvidenceRepository::class, DbalBootstrapEvidenceRepository::class);
    $services->set(BootstrapSuperAdminHandler::class)->autowire()->autoconfigure();
    foreach ([BootstrapSuperAdminCommand::class, BootstrapInvitationCommand::class] as $command) {
        $services->set($command)->autowire()->autoconfigure()
            ->arg('$kernelEnvironment', '%kernel.environment%')
            ->arg('$configuredOrigin', '%env(default::APP_ORIGIN)%')
            ->arg('$verifiedCheckoutOrigin', '%env(default::APP_VERIFIED_ACCOUNT_ORIGIN)%');
    }
    $services->get(BootstrapSuperAdminCommand::class)->arg('$bootstrapEmailFile', '%env(resolve:ACCOUNT_BOOTSTRAP_EMAIL_FILE)%');
    $container->parameters()->set('env(ACCOUNT_BOOTSTRAP_EMAIL_FILE)', '%kernel.project_dir%/var/account/first-admin');

    $container->parameters()->set('env(ACCOUNT_DELIVERY_KEY_FILE)', '%kernel.project_dir%/var/account/delivery.key');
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

    $services->set(AccountClock::class);
    $services->alias(Clock::class, AccountClock::class);
    $services->set(RandomActivationCredentialGenerator::class);
    $services->alias(ActivationCredentialGenerator::class, RandomActivationCredentialGenerator::class);
    $services->set(RandomPasswordResetCredentialGenerator::class);
    $services->alias(PasswordResetCredentialGenerator::class, RandomPasswordResetCredentialGenerator::class);

    // The local worker consumes committed work; no synchronous delivery subscriber is registered.
    foreach (
        [
            ManagedAccountPolicy::class,
            AccountAuthInput::class,
            AccountCatalogQueries::class,
            AccountCatalogResponse::class,
            CurrentPrincipalResponder::class,
            AccountResponse::class,
            SessionLifecycle::class,
            SessionRevocationService::class,
            TokenIssuer::class,
            UserAuthentication::class,
            PasswordManagement::class,
            GetUserByIdHandler::class,
            ListUsersHandler::class,
            GetRoleByIdHandler::class,
            ListRolesHandler::class,
            GetPermissionByIdHandler::class,
            ListPermissionsHandler::class,
            RequestPasswordResetHandler::class,
            DeliverUserInvitationHandler::class,
            DeliverPasswordResetHandler::class,
            ExpireInvitationDeliveryHandler::class,
            ExpirePasswordResetDeliveryHandler::class,
            FindInvitationDeliveryStatusHandler::class
        ] as $service
    ) {
        $services->set($service)->autowire()->autoconfigure();
    }
    $services->set(DeliverAccountCredentialsCommand::class)->autowire()->autoconfigure()
        ->arg('$configuredOrigin', '%env(default::APP_ORIGIN)%')
        ->arg('$verifiedCheckoutOrigin', '%env(default::APP_VERIFIED_ACCOUNT_ORIGIN)%');

    $services->set(AccountDeliverySchedule::class)->autoconfigure()->args([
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
