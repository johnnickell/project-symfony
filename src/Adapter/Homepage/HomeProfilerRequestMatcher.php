<?php

declare(strict_types=1);

namespace App\Adapter\Homepage;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestMatcherInterface;

/**
 * Class HomeProfilerRequestMatcher
 *
 * Limits local profile URLs to plain homepage visits
 */
final class HomeProfilerRequestMatcher implements RequestMatcherInterface
{
    /**
     * @inheritDoc
     */
    public function matches(Request $request): bool
    {
        return $request->getRealMethod() === 'GET' && $request->getRequestUri() === '/';
    }
}
