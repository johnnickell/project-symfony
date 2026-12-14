<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Adapter\Http\Middleware\AccountWebKernel;
use App\Adapter\Kernel;
use Fight\Common\Adapter\Middleware\Symfony\JsonRequestMiddleware;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests the JSON middleware journey
 */
#[CoversNothing]
final class JsonMiddlewareTest extends TestCase
{
    /**
     * Tests JSON middleware and JSend output with an isolated fixture route
     */
    public function testTheWebMiddlewareReturnsANativeJSendResponse(): void
    {
        $testKernel = new Kernel('test', true);
        $kernel = new AccountWebKernel($testKernel);
        self::assertInstanceOf(JsonRequestMiddleware::class, $kernel);

        $request = Request::create(
            '/_test/json-journey',
            'POST',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: '{"capability":"messenger"}'
        );

        try {
            $response = $kernel->handle($request);

            self::assertSame(200, $response->getStatusCode());
            self::assertSame('application/json', $response->headers->get('Content-Type'));
            self::assertSame(
                ['status' => 'success', 'data' => ['accepted' => ['capability' => 'messenger']]],
                json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR)
            );
        } finally {
            if (isset($response)) {
                $kernel->terminate($request, $response);
            }

            $testKernel->shutdown();
        }
    }
}
