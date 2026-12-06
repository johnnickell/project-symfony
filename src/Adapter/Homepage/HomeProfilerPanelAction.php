<?php

declare(strict_types=1);

namespace App\Adapter\Homepage;

use Closure;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Class HomeProfilerPanelAction
 *
 * Opens the homepage profile on Performance instead of Request / Response
 */
#[Exclude]
final readonly class HomeProfilerPanelAction
{
    /**
     * Constructs HomeProfilerPanelAction
     *
     * @param Closure $showPanel
     *
     * @phpstan-param Closure(Request, string): Response $showPanel
     */
    public function __construct(private Closure $showPanel)
    {
    }

    /**
     * Handles profile requests with timing as the default panel
     */
    public function handle(Request $request, string $token): Response
    {
        $request->query->set('panel', $request->query->get('panel', 'time'));

        return ($this->showPanel)($request, $token);
    }
}
