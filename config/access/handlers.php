<?php

declare(strict_types=1);

use App\Adapter\Http\Account\SessionAdministration;
use App\Adapter\Persistence\Access\GuardedAccountCommit;
use Fight\AccessControl\Application\AccessControl\ActivationGrant\CommandHandler\DeliverUserInvitationHandler;
use Fight\AccessControl\Application\AccessControl\ActivationGrant\CommandHandler\ExpireInvitationDeliveryHandler;
use Fight\AccessControl\Application\AccessControl\ActivationGrant\CommandHandler\ResendInvitationDeliveryHandler;
use Fight\AccessControl\Application\AccessControl\ActivationGrant\CommandHandler\RetryInvitationDeliveryHandler;
use Fight\AccessControl\Application\AccessControl\ActivationGrant\QueryHandler\FindInvitationDeliveryStatusHandler;
use Fight\AccessControl\Application\AccessControl\Bootstrap\CommandHandler\BootstrapSuperAdminHandler;
use Fight\AccessControl\Application\AccessControl\PasswordResetGrant\CommandHandler\DeliverPasswordResetHandler;
use Fight\AccessControl\Application\AccessControl\PasswordResetGrant\CommandHandler\ExpirePasswordResetDeliveryHandler;
use Fight\AccessControl\Application\AccessControl\PasswordResetGrant\CommandHandler\RequestPasswordResetHandler;
use Fight\AccessControl\Application\AccessControl\Permission\QueryHandler\GetPermissionByIdHandler;
use Fight\AccessControl\Application\AccessControl\Permission\QueryHandler\ListPermissionsHandler;
use Fight\AccessControl\Application\AccessControl\RefreshSession\CommandHandler\RevokeSessionHandler;
use Fight\AccessControl\Application\AccessControl\RefreshSession\QueryHandler\ListActiveSessionsHandler;
use Fight\AccessControl\Application\AccessControl\RefreshSession\Service\SessionAdministrationAuthorization;
use Fight\AccessControl\Application\AccessControl\Role\CommandHandler\CreateCustomRoleHandler;
use Fight\AccessControl\Application\AccessControl\Role\CommandHandler\GrantPermissionToCustomRoleHandler;
use Fight\AccessControl\Application\AccessControl\Role\CommandHandler\RemoveCustomRoleHandler;
use Fight\AccessControl\Application\AccessControl\Role\CommandHandler\RenameCustomRoleHandler;
use Fight\AccessControl\Application\AccessControl\Role\CommandHandler\RevokePermissionFromCustomRoleHandler;
use Fight\AccessControl\Application\AccessControl\Role\QueryHandler\GetRoleByIdHandler;
use Fight\AccessControl\Application\AccessControl\Role\QueryHandler\ListRolesHandler;
use Fight\AccessControl\Application\AccessControl\User\CommandHandler\AssignRoleToUserHandler;
use Fight\AccessControl\Application\AccessControl\User\CommandHandler\CorrectPendingInvitationHandler;
use Fight\AccessControl\Application\AccessControl\User\CommandHandler\DisableUserHandler;
use Fight\AccessControl\Application\AccessControl\User\CommandHandler\EnableUserHandler;
use Fight\AccessControl\Application\AccessControl\User\CommandHandler\InvitePendingUserHandler;
use Fight\AccessControl\Application\AccessControl\User\CommandHandler\RemoveRoleFromUserHandler;
use Fight\AccessControl\Application\AccessControl\User\CommandHandler\RestoreUserHandler;
use Fight\AccessControl\Application\AccessControl\User\QueryHandler\GetUserByIdHandler;
use Fight\AccessControl\Application\AccessControl\User\QueryHandler\ListUsersHandler;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

return static function (ContainerConfigurator $container): void {
    $services = $container->services();
    $services->defaults()->autowire()->autoconfigure();

    $services->alias(SessionAdministrationAuthorization::class, SessionAdministration::class);

    $guardedHandlers = [
        InvitePendingUserHandler::class, AssignRoleToUserHandler::class, RemoveRoleFromUserHandler::class,
        RetryInvitationDeliveryHandler::class,
        ResendInvitationDeliveryHandler::class
    ];
    foreach ($guardedHandlers as $handler) {
        $services->set($handler)->arg('$unitOfWork', service(GuardedAccountCommit::class));
    }

    // The local worker consumes committed work; no synchronous delivery subscriber is registered.
    foreach (
        [
            BootstrapSuperAdminHandler::class,
            CorrectPendingInvitationHandler::class,
            DisableUserHandler::class,
            EnableUserHandler::class,
            RestoreUserHandler::class,
            ListActiveSessionsHandler::class,
            RevokeSessionHandler::class,
            CreateCustomRoleHandler::class,
            RenameCustomRoleHandler::class,
            RemoveCustomRoleHandler::class,
            GrantPermissionToCustomRoleHandler::class,
            RevokePermissionFromCustomRoleHandler::class,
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
        ] as $handler
    ) {
        $services->set($handler);
    }
};
