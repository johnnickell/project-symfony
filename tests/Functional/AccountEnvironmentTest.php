<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests direct HTTPS account admission without the local tooling profile
 */
#[CoversNothing]
final class AccountEnvironmentTest extends TestCase
{
    /**
     * Serves the account API and enforces its configured origin in arbitrary environments
     */
    #[TestWith(['prod'])]
    #[TestWith(['foobar'])]
    #[TestWith(['dev'])]
    #[TestWith(['test'])]
    public function testAccountCsrfUsesTheConfiguredOrigin(string $environment): void
    {
        $origin = 'https://account.example.test';
        $original = $_SERVER;
        $file = tempnam(sys_get_temp_dir(), 'account-csrf-');
        self::assertIsString($file);

        try {
            unset($_SERVER['LOCAL_PRIVATE_DIAGNOSTICS']);
            $factory = require dirname(__DIR__, 2).'/public/index.php';
            $web = $factory(['APP_ENV' => $environment, 'APP_DEBUG' => true]);

            file_put_contents($file, bin2hex(random_bytes(32)));
            $_SERVER['APP_ORIGIN'] = $origin;
            $_SERVER['ACCOUNT_CSRF_KEY_FILE'] = $file;

            $request = Request::create($origin.'/api/v1/auth/csrf');
            $response = $web->handle($request);
            $web->terminate($request, $response);
            self::assertSame(200, $response->getStatusCode());
            self::assertSame('no-store', $response->headers->get('Cache-Control'));
            $cookies = $response->headers->getCookies();
            self::assertCount(1, $cookies);
            self::assertNull($cookies[0]->getDomain());
            self::assertTrue($cookies[0]->isSecure());

            $request = Request::create(
                $origin.'/api/v1/auth/csrf',
                server: ['HTTP_ORIGIN' => 'https://other.example.test']
            );
            $response = $web->handle($request);
            $web->terminate($request, $response);
            self::assertSame(403, $response->getStatusCode());
        } finally {
            $_SERVER = $original;
            unlink($file);
        }
    }
}
