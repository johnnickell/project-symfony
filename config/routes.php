<?php

declare(strict_types=1);

namespace Symfony\Component\Routing\Loader\Configurator;

use App\Adapter\Account\Http\AccountCatalog;
use App\Adapter\Account\Http\AccountValidationAction;
use App\Adapter\Account\Http\ActivateInvitationAction;
use App\Adapter\Account\Http\ChangeCustomRoleAction;
use App\Adapter\Account\Http\ChangePasswordAction;
use App\Adapter\Account\Http\ChangeUserLifecycleAction;
use App\Adapter\Account\Http\ChangeUserRoleAction;
use App\Adapter\Account\Http\CompletePasswordResetAction;
use App\Adapter\Account\Http\CsrfBootstrapAction;
use App\Adapter\Account\Http\CurrentPrincipalAction;
use App\Adapter\Account\Http\IssueInvitationAction;
use App\Adapter\Account\Http\ListAccountCatalogAction;
use App\Adapter\Account\Http\ListAccountSessionsAction;
use App\Adapter\Account\Http\LoginAction;
use App\Adapter\Account\Http\LogoutAction;
use App\Adapter\Account\Http\ReadAccountCatalogAction;
use App\Adapter\Account\Http\ReadInvitationStatusAction;
use App\Adapter\Account\Http\ReadRoleMembershipAction;
use App\Adapter\Account\Http\RecoverInvitationAction;
use App\Adapter\Account\Http\RefreshAction;
use App\Adapter\Account\Http\RequestPasswordResetAction;
use App\Adapter\Account\Http\RevokeAccountSessionAction;
use App\Adapter\Account\Http\RoleMutation;
use App\Adapter\Account\Http\UserLifecycleOperation;
use App\Adapter\Homepage\HomeAction;
use App\Adapter\Homepage\HomeProfilerPanelAction;

return static function (RoutingConfigurator $routes): void {
    $routes->add('homepage', '/')
        ->controller(HomeAction::class.'::handle')
        ->methods(['GET']);

    $routes->add('account_shell', '/{workspacePath}')
        ->controller(HomeAction::class.'::handle')
        ->requirements([
            'workspacePath' => implode('', [
                'login|activate|reset-password(?:/complete)?|account(?:/password|/sessions)?',
                '|admin/(?:users(?:/[a-f0-9-]{36})?|roles|permissions|invitations/[a-f0-9-]{36}',
                '|invite(?:-super-admin)?)'
            ])
        ])
        ->methods(['GET']);

    if ($routes->env() === 'test') {
        $routes->import('../tests/Fixture/Http/routes.php');
    }

    if ($routes->env() === 'dev') {
        $routes->import('@WebProfilerBundle/Resources/config/routing/wdt.php')->prefix('/_wdt');
        // Keep profile viewing, but not the recipe's PHP-info, source or exception endpoints.
        $profiler = $routes->collection()->prefix('/_profiler');
        $profiler->add('_profiler_home', '/')->controller('web_profiler.controller.profiler::homeAction');
        $profiler->add('_profiler_search', '/search')->controller('web_profiler.controller.profiler::searchAction');
        $profiler->add('_profiler_search_bar', '/search_bar')
            ->controller('web_profiler.controller.profiler::searchBarAction');
        $profiler->add('_profiler_font', '/font/{fontName}.woff2')
            ->controller('web_profiler.controller.profiler::fontAction');
        $profiler->add('_profiler_search_results', '/{token}/search/results')
            ->controller('web_profiler.controller.profiler::searchResultsAction');
        $profiler->add('_profiler', '/{token}')->controller(HomeProfilerPanelAction::class.'::handle');
    }

    if ($routes->env() !== 'local') {
        return;
    }

    $routes->add('account_csrf', '/api/v1/auth/csrf')
        ->defaults(['_account_no_bearer_method' => 'GET'])
        ->controller(CsrfBootstrapAction::class.'::handle')
        ->methods(['GET']);
    $routes->add('account_me', '/api/v1/me')
        ->controller(CurrentPrincipalAction::class.'::handle')
        ->methods(['GET']);
    $routes->add('account_form_schema', '/api/v1/validations/{formName}')
        ->defaults(['_account_no_bearer_method' => 'GET'])
        ->controller(AccountValidationAction::class.'::handle')
        ->methods(['GET']);
    foreach (['own' => 'me', 'other' => 'users/{userId}'] as $scope => $owner) {
        $path = '/api/v1/'.$owner.'/sessions';
        $routes->add('account_'.$scope.'_sessions', $path)
            ->defaults(['_account_read_with_query' => true])
            ->controller(ListAccountSessionsAction::class.'::handle')->methods(['GET']);
        $routes->add('account_revoke_'.$scope.'_session', $path.'/{sessionId}')
            ->controller(RevokeAccountSessionAction::class.'::handle')->methods(['DELETE']);
    }
    foreach (['users', 'roles', 'permissions'] as $catalog) {
        $path = '/api/v1/'.$catalog;
        $catalogDefaults = ['catalog' => $catalog, '_account_permission' => AccountCatalog::from($catalog)->permission()];
        $routes->add('account_list_'.$catalog, $path)
            ->defaults($catalogDefaults + ['_account_read_with_query' => true])
            ->controller(ListAccountCatalogAction::class.'::handle')->methods(['GET']);
        $routes->add('account_read_'.$catalog, $path.'/{recordId}')
            ->defaults($catalogDefaults)
            ->controller(ReadAccountCatalogAction::class.'::handle')->methods(['GET']);
    }
    foreach (['disable', 'enable', 'restore'] as $operation) {
        $routes->add('account_user_'.$operation, '/api/v1/users/{userId}/'.$operation)
            ->defaults(['operation' => $operation, '_account_permission' => UserLifecycleOperation::from($operation)->permission()])
            ->controller(ChangeUserLifecycleAction::class.'::handle')->methods(['POST']);
    }
    foreach (['PUT' => true, 'DELETE' => false] as $method => $assign) {
        $routes->add('account_user_role_'.strtolower($method), '/api/v1/users/{userId}/roles/{roleId}')
            ->defaults(['assign' => $assign])
            ->controller(ChangeUserRoleAction::class.'::handle')->methods([$method]);
    }
    $routes->add('account_role_membership', '/api/v1/roles/{roleId}/permissions')
        ->controller(ReadRoleMembershipAction::class.'::handle')->methods(['GET']);
    foreach (RoleMutation::cases() as $intent) {
        $suffix = match ($intent) {
            RoleMutation::CREATE => '',
            RoleMutation::RENAME, RoleMutation::REMOVE => '/{roleId}',
            RoleMutation::GRANT, RoleMutation::REVOKE => '/{roleId}/permissions/{permissionId}'
        };
        $routes->add('account_role_'.$intent->value, '/api/v1/roles'.$suffix)
            ->defaults(['operation' => $intent->value, '_account_permission' => $intent->permission()])
            ->controller(ChangeCustomRoleAction::class.'::handle')->methods([$intent->method()]);
    }
    $routes->add('account_invitation_issue', '/api/v1/invitations')
        ->controller(IssueInvitationAction::class.'::handle')->methods(['POST']);
    $invitation = '/api/v1/invitations/{userId}';
    $routes->add('account_invitation_status', $invitation)
        ->controller(ReadInvitationStatusAction::class.'::handle')->methods(['GET']);
    foreach (['retry' => 'POST', 'resend' => 'POST', 'email' => 'PATCH'] as $operation => $method) {
        $routes->add('account_invitation_'.$operation, $invitation.'/'.$operation)
            ->defaults(['operation' => $operation])
            ->controller(RecoverInvitationAction::class.'::handle')->methods([$method]);
    }
    $mutations = [
        'login'                   => LoginAction::class,
        'refresh'                 => RefreshAction::class,
        'logout'                  => LogoutAction::class,
        'activate'                => ActivateInvitationAction::class,
        'password-reset'          => RequestPasswordResetAction::class,
        'password-reset/complete' => CompletePasswordResetAction::class,
    ];
    foreach ($mutations as $path => $action) {
        $name = 'account_'.str_replace(['/', '-'], '_', $path);
        $routes->add($name, '/api/v1/auth/'.$path)->defaults(['_account_no_bearer_method' => 'POST'])
            ->controller($action.'::handle')->methods(['POST']);
    }
    $routes->add('account_password_change', '/api/v1/auth/password/change')
        ->controller(ChangePasswordAction::class.'::handle')->methods(['POST']);
};
