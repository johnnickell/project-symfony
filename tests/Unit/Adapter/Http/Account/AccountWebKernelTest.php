<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Http\Account;

use App\Adapter\Http\Middleware\AccountWebKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Protects account input from the starter's eager JSON decoding
 */
#[CoversClass(AccountWebKernel::class)]
final class AccountWebKernelTest extends TestCase
{
    /**
     * Keeps cookies while emitting the account client's exact no-store directive
     */
    public function testEmitsThePackedClientsExactJsonCacheHeaderAndKeepsCookies(): void
    {
        $kernel = $this->createStub(HttpKernelInterface::class);
        $inner = new JsonResponse(['status' => 'success'], headers: ['Cache-Control' => 'no-store']);
        $cookie = Cookie::create('account-test', 'synthetic', path: '/api/v1/auth', secure: true);
        $inner->headers->setCookie($cookie);
        $kernel->method('handle')->willReturn($inner);

        $response = new AccountWebKernel($kernel)->handle(Request::create('/api/v1/auth/csrf'));

        self::assertSame('application/json', $response->headers->get('Content-Type'));
        self::assertSame('no-store', $response->headers->get('Cache-Control'));
        self::assertSame([$cookie], $response->headers->getCookies());
    }

    /**
     * Leaves malformed account JSON for the account guard while preserving the existing middleware elsewhere
     */
    public function testDelegatesParsingToTheOwningBoundary(): void
    {
        $kernel = $this->createMock(HttpKernelInterface::class);
        $kernel->expects($this->exactly(2))->method('handle')->willReturnCallback(static function (
            Request $request
        ): Response {
            if ($request->getPathInfo() === '/api/v1/auth/login') {
                self::assertSame([], $request->request->all());
                self::assertSame('{synthetic-malformed', $request->getContent());

                return new Response('', 403);
            }

            self::assertSame(['fixture' => true], $request->request->all());

            return new Response('', 200);
        });
        $wrapper = new AccountWebKernel($kernel);
        $server = ['CONTENT_TYPE' => 'application/json'];
        $account = Request::create('/api/v1/auth/login', 'POST', server: $server, content: '{synthetic-malformed');
        $existing = Request::create('/_test/json-journey', 'POST', server: $server, content: '{"fixture":true}');
        self::assertSame(403, $wrapper->handle($account)->getStatusCode());
        self::assertSame(200, $wrapper->handle($existing)->getStatusCode());
    }
}
