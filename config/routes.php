<?php

declare(strict_types=1);

namespace Symfony\Component\Routing\Loader\Configurator;

use App\Adapter\Http\Action\Web\HomeAction;
use App\Adapter\Http\Action\Web\HomeProfilerPanelAction;
use App\Adapter\Http\Action\Web\WorkspaceShellAction;

return static function (RoutingConfigurator $routes): void {
    $routes->import(HomeAction::class, 'attribute');
    $routes->import(WorkspaceShellAction::class, 'attribute');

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
        $routes->import(HomeProfilerPanelAction::class, 'attribute');
    }

    if ($routes->env() === 'local') {
        $routes->import('../src/Adapter/Http/Action/Api/', 'attribute');
    }
};
