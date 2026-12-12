<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Adapter\Kernel;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests the opt-in development profiler scope
 */
#[CoversNothing]
final class HomeProfilerTest extends TestCase
{
    /**
     * Tests that only a plain homepage GET receives a separate profile
     */
    #[DataProvider('requests')]
    public function testProfilesOnlyThePlainHomepage(string $uri, string $method, bool $profiled): void
    {
        $kernel = new Kernel('dev', true);
        $request = Request::create($uri, $method);
        $response = $kernel->handle($request);

        try {
            self::assertSame($profiled, $response->headers->has('X-Debug-Token'));
        } finally {
            $kernel->terminate($request, $response);
            $kernel->shutdown();
        }
    }

    /**
     * Supplies home, workspace, and reserved requests
     *
     * @return iterable<string, array{string, string, bool}>
     */
    public static function requests(): iterable
    {
        yield 'homepage' => ['/', 'GET', true];
        yield 'homepage query' => ['/?example=value', 'GET', false];
        yield 'homepage POST' => ['/', 'POST', false];
        yield 'homepage HEAD' => ['/', 'HEAD', false];
        yield 'account API' => ['/api/v1/auth/csrf', 'GET', false];
        yield 'account shell' => ['/activate', 'GET', false];
        yield 'nested shell' => ['/workspace/new/nested', 'GET', false];
        yield 'toolbar' => ['/_wdt/123456', 'GET', false];
    }
}
