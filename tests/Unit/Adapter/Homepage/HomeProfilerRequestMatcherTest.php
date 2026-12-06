<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Homepage;

use App\Adapter\Homepage\HomeProfilerRequestMatcher;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests the homepage profiler's request scope
 */
#[CoversClass(HomeProfilerRequestMatcher::class)]
final class HomeProfilerRequestMatcherTest extends TestCase
{
    /**
     * Tests that only a plain GET to the homepage is eligible for a profile
     */
    #[DataProvider('requests')]
    public function testLimitsProfileUrls(string $uri, string $method, bool $allowed): void
    {
        self::assertSame($allowed, new HomeProfilerRequestMatcher()->matches(Request::create($uri, $method)));
    }

    /**
     * Supplies homepage, account and profiler requests
     *
     * @return iterable<array{string, string, bool}>
     */
    public static function requests(): iterable
    {
        yield 'homepage' => ['/', 'GET', true];
        yield 'homepage query' => ['/?example=value', 'GET', false];
        yield 'homepage POST' => ['/', 'POST', false];
        yield 'account API' => ['/api/v1/auth/csrf', 'GET', false];
        yield 'account shell' => ['/activate', 'GET', false];
        yield 'toolbar' => ['/_wdt/123456', 'GET', false];
    }
}
