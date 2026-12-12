<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Adapter\Kernel;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests the homepage HTTP journey
 */
#[CoversNothing]
final class HomePageTest extends TestCase
{
    /**
     * Tests preserved routing and safe configured HTML rendering
     */
    #[DataProvider('applicationNames')]
    public function testTheHomePagePreservesItsPresentation(?string $name, string $expectedTitle): void
    {
        $previousEnvironment = getenv('APP_NAME');
        $previousEnv = $_ENV;
        $previousServer = $_SERVER;
        unset($_ENV['APP_NAME'], $_SERVER['APP_NAME']);
        putenv($name === null ? 'APP_NAME' : 'APP_NAME='.$name);
        $kernel = new Kernel('test', true);
        $request = Request::create('/');

        try {
            $response = $kernel->handle($request);

            self::assertSame('homepage', $request->attributes->get('_route'));
            self::assertSame(200, $response->getStatusCode());
            self::assertSame('text/html; charset=UTF-8', $response->headers->get('Content-Type'));
            self::assertStringContainsString('<title>'.$expectedTitle.'</title>', (string) $response->getContent());
            self::assertStringContainsString('<h1>Symfony account workspace</h1>', (string) $response->getContent());
            self::assertStringContainsString(
                '<p>Manage account and access in this starter.</p>',
                (string) $response->getContent()
            );
        } finally {
            if (isset($response)) {
                $kernel->terminate($request, $response);
            }

            $kernel->shutdown();
            $_ENV = $previousEnv;
            $_SERVER = $previousServer;
            putenv($previousEnvironment === false ? 'APP_NAME' : 'APP_NAME='.$previousEnvironment);
        }
    }

    /**
     * Tests direct account entry loads the asset shell
     */
    #[DataProvider('workspacePaths')]
    public function testAccountEntryUsesTheLocalAssetShell(string $path): void
    {
        $kernel = new Kernel('test', true);
        $request = Request::create($path);
        $response = $kernel->handle($request);

        try {
            self::assertSame('account_shell', $request->attributes->get('_route'));
            self::assertSame(200, $response->getStatusCode());
            $html = (string) $response->getContent();
            self::assertStringContainsString('<script src="/dist/bootstrap.js"></script>', $html);
            self::assertStringContainsString('<script src="/dist/app.js" defer></script>', $html);
        } finally {
            $kernel->terminate($request, $response);
            $kernel->shutdown();
        }
    }

    /**
     * Supplies an established link and an unenumerated browser path
     *
     * @return iterable<array{string}>
     */
    public static function workspacePaths(): iterable
    {
        yield ['/admin/roles?sort=Name'];
        yield ['/workspace/new/nested'];
    }

    /**
     * Tests that reserved paths and non-browser methods never render the shell
     */
    #[DataProvider('nonShellRequests')]
    public function testNonShellRequestsKeepRoutingFailures(string $path, string $method, int $status): void
    {
        $kernel = new Kernel('test', true);
        $request = Request::create($path, $method);
        $response = $kernel->handle($request);

        try {
            self::assertSame($status, $response->getStatusCode());
            self::assertStringNotContainsString('/dist/bootstrap.js', (string) $response->getContent());
        } finally {
            $kernel->terminate($request, $response);
            $kernel->shutdown();
        }
    }

    /**
     * Supplies requests that the fallback must not capture
     *
     * @return iterable<array{string, string, int}>
     */
    public static function nonShellRequests(): iterable
    {
        yield ['/api/v1/unknown', 'GET', 404];
        yield ['/%61pi%2Fv1/unknown', 'GET', 404];
        yield ['/mcp/missing', 'GET', 404];
        yield ['/_profiler/missing', 'GET', 404];
        yield ['/_mail', 'GET', 404];
        yield ['/.well-known/unknown', 'GET', 404];
        yield ['/dist/missing', 'GET', 404];
        yield ['/missing.svg', 'GET', 404];
        yield ['/healthz', 'GET', 404];
        yield ['/workspace/new/nested', 'POST', 405];
    }

    /**
     * Supplies baseline title expectations independent of the presentation implementation
     *
     * @return iterable<string, array{?string, string}>
     */
    public static function applicationNames(): iterable
    {
        yield 'default name' => [null, 'Fight Symfony Starter'];
        yield 'configured name' => ['Configured Starter', 'Configured Starter'];
        yield 'escaped name' => [
            'Configured <Starter> & "Friends"',
            'Configured &lt;Starter&gt; &amp; &quot;Friends&quot;'
        ];
    }
}
