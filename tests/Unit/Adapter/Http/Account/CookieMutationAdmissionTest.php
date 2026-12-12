<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Http\Account;

use App\Adapter\Http\Security\Account\AccountCookies;
use App\Adapter\Http\Security\Account\CookieMutationAdmission;
use Fight\Common\Application\Error\Exception\PermissionDenied;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests the exact transport and proof required for an account cookie mutation
 */
#[CoversClass(CookieMutationAdmission::class)]
final class CookieMutationAdmissionTest extends TestCase
{
    private const string ORIGIN = 'https://account-test.localhost:18443';

    private const int NOW = 1_800_000_000;

    private const string NONCE = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';

    /**
     * Admits a proof only for the exact nonce, configured origin and active period
     */
    public function testAdmitsTheBoundProof(): void
    {
        $guard = self::admission();
        $request = self::request($guard);
        $request->headers->set('Sec-Fetch-Mode', 'cors');
        $request->headers->set('Sec-Fetch-Dest', 'empty');
        $request->headers->set('Sec-Fetch-Site', 'same-origin');

        $guard->assertMutation($request, self::NOW + 899);

        $this->expectException(PermissionDenied::class);

        $guard->assertMutation($request, self::NOW + 900);
    }

    /**
     * Rejects an insecure origin configuration
     */
    public function testRejectsInsecureOriginConfiguration(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new CookieMutationAdmission('http://account-test.localhost', random_bytes(32));
    }

    /**
     * Rejects malformed bootstrap nonces before issuing a proof
     */
    public function testRejectsInvalidProofRequest(): void
    {
        $this->expectException(InvalidArgumentException::class);

        self::admission()->issueProof('not a nonce', self::NOW);
    }

    /**
     * Rejects unadmitted transport or a proof for another browser
     *
     * @phpstan-param string|list<string> $value
     */
    #[DataProvider('refusedHeaders')]
    public function testRejectsUnadmittedHeader(string $header, string|array $value): void
    {
        $guard = self::admission();
        $request = self::request($guard);
        $request->headers->set($header, $value);

        $this->expectException(PermissionDenied::class);

        $guard->assertMutation($request, self::NOW);
    }

    /**
     * Supplies each transport requirement separately
     *
     * @return iterable<string, array{string, string|list<string>}>
     */
    public static function refusedHeaders(): iterable
    {
        yield 'wrong origin' => ['Origin', 'https://other.localhost:18443'];
        yield 'repeated origin' => ['Origin', [self::ORIGIN, self::ORIGIN]];
        yield 'ambiguous proof' => ['X-CSRF-Proof', ['one', 'two']];
        yield 'same site without same origin' => ['Sec-Fetch-Site', 'same-site'];
        yield 'top level navigation' => ['Sec-Fetch-Mode', 'navigate'];
        yield 'nonempty destination' => ['Sec-Fetch-Dest', 'document'];
        yield 'user initiated navigation' => ['Sec-Fetch-User', '?1'];
        yield 'forwarded origin' => ['X-Forwarded-Host', 'account-test.localhost'];
        yield 'content type' => ['Content-Type', 'text/plain'];
        yield 'missing nonce' => ['Cookie', 'other=value'];
        yield 'wrong nonce' => ['Cookie', AccountCookies::NONCE.'='.str_repeat('a', 64)];
        yield 'duplicate nonce' => ['Cookie', AccountCookies::NONCE.'='.self::NONCE.'; '.AccountCookies::NONCE];
    }

    /**
     * Creates an admission instance with a test-only key
     */
    private static function admission(): CookieMutationAdmission
    {
        return new CookieMutationAdmission(self::ORIGIN, random_bytes(32));
    }

    /**
     * Creates a synthetic cookie request with correct same-origin headers
     */
    private static function request(CookieMutationAdmission $guard): Request
    {
        return Request::create(self::ORIGIN.'/api/v1/auth/refresh', 'POST', server: [
            'HTTP_ORIGIN'       => self::ORIGIN,
            'HTTP_COOKIE'       => AccountCookies::NONCE.'='.self::NONCE,
            'HTTP_X_CSRF_PROOF' => $guard->issueProof(self::NONCE, self::NOW)['proof'],
            'CONTENT_TYPE'      => 'application/json; charset=utf-8'
        ]);
    }
}
