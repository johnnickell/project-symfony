<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Http\Account;

use App\Adapter\Http\Action\Api\V1\Auth\CsrfBootstrapAction;
use App\Adapter\Http\Responder\Api\V1\Auth\CsrfBootstrapResponder;
use App\Adapter\Http\Security\Account\AccountCookies;
use App\Adapter\Http\Security\Account\CookieMutationAdmission;
use DateTimeImmutable;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests issuance, safe input rejection and reuse of the nonce-bound proof
 */
#[CoversClass(CsrfBootstrapAction::class)]
#[CoversClass(CsrfBootstrapResponder::class)]
#[CoversClass(CookieMutationAdmission::class)]
#[CoversClass(AccountCookies::class)]
final class CsrfBootstrapTest extends TestCase
{
    private const string ORIGIN = 'https://symfony.example.test';

    private const string PATH = '/api/v1/auth/csrf';

    private const int NOW = 1_800_000_000;

    /**
     * Sets a host-only nonce and returns only proof data valid for that nonce until its deadline
     */
    public function testIssuesAndReusesNonce(): void
    {
        $admission = new CookieMutationAdmission(self::ORIGIN, str_repeat('c', 32));
        $subject = $this->action($admission);
        $request = Request::create(self::ORIGIN.self::PATH);
        $request->headers->set('Cookie', AccountCookies::NONCE.'=invalid');

        $response = $subject->handle($request);
        $data = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('success', $data['status']);
        self::assertSame(['proof', 'expires_at'], array_keys($data['data']));
        self::assertSame(self::NOW + 900, $data['data']['expires_at']);
        [$nonce] = $response->headers->getCookies();
        self::assertSame(AccountCookies::NONCE, $nonce->getName());
        self::assertNull($nonce->getDomain());
        self::assertSame('/api/v1/auth', $nonce->getPath());
        self::assertTrue($nonce->isSecure());
        self::assertTrue($nonce->isHttpOnly());
        self::assertSame('strict', $nonce->getSameSite());
        $value = $nonce->getValue();
        self::assertNotNull($value);
        self::assertStringNotContainsString($value, (string) $response->getContent());
        $cookie = AccountCookies::NONCE.'='.$value;
        $mutation = Request::create(self::ORIGIN.'/api/v1/auth/refresh', 'POST', server: [
            'CONTENT_TYPE'      => 'application/json',
            'HTTP_ORIGIN'       => self::ORIGIN,
            'HTTP_COOKIE'       => $cookie,
            'HTTP_X_CSRF_PROOF' => $data['data']['proof']
        ]);
        $admission->assertMutation($mutation, self::NOW);
        $request->headers->set('Cookie', $cookie);
        $reuse = $subject->handle($request);
        self::assertSame([], $reuse->headers->getCookies());
        self::assertSame($response->getContent(), $reuse->getContent());
    }

    /**
     * Rejects invalid inputs without issuing or exposing a nonce or raw request error
     *
     * @phpstan-param array<string, string|list<string>> $headers
     */
    #[DataProvider('rejectedRequests')]
    public function testRejectsUntrustedOrUnexpectedRequests(
        string $url,
        array $headers,
        string $body,
        int $status
    ): void {
        $request = Request::create($url, content: $body);
        $request->headers->add($headers);

        $response = $this->action(new CookieMutationAdmission(self::ORIGIN, str_repeat('c', 32)))->handle($request);

        self::assertSame($status, $response->getStatusCode());
        self::assertSame([], $response->headers->getCookies());
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $body = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([
            'status' => 'fail',
            'data'   => ['message' => $status === 403 ? 'Permission denied.' : 'Invalid input.']
        ], $body);
    }

    /**
     * Defines public bootstrap requests which cannot establish trusted provenance or valid input
     *
     * @return iterable<string, array{string, array<string, string|list<string>>, string, int}>
     */
    public static function rejectedRequests(): iterable
    {
        $url = self::ORIGIN.self::PATH;
        yield 'plain HTTP' => ['http://symfony.example.test'.self::PATH, [], '', 403];
        yield 'non-canonical host' => [$url, ['Host' => 'SYMFONY.example.test'], '', 403];
        yield 'foreign Origin' => [$url, ['Origin' => 'https://other.example.test'], '', 403];
        yield 'cross-site' => [$url, ['Sec-Fetch-Site' => 'cross-site'], '', 403];
        yield 'query' => [$url.'?extra=1', [], '', 400];
        yield 'body' => [$url, [], '{}', 400];
        yield 'content type' => [$url, ['Content-Type' => 'application/json'], '', 400];
        yield 'duplicate headers' => [$url, ['Cookie' => ['foo=bar', 'baz=bam']], '', 400];
        $name = AccountCookies::NONCE;
        yield 'duplicate nonce' => [$url, ['Cookie' => $name.'=a; '.$name.'=b'], '', 400];
        yield 'malformed nonce pair' => [$url, ['Cookie' => AccountCookies::NONCE], '', 400];
    }

    /**
     * Uses a fixed clock so proof and expiry can be checked exactly
     */
    private function action(CookieMutationAdmission $admission): CsrfBootstrapAction
    {
        $clock = $this->createStub(Clock::class);
        $clock->method('now')->willReturn(new DateTimeImmutable('@'.self::NOW));

        return new CsrfBootstrapAction($admission, new AccountCookies(), $clock, new CsrfBootstrapResponder());
    }
}
