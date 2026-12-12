<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Http\Account;

use App\Adapter\Http\Security\Account\AccountCookies;
use DateTimeImmutable;
use Fight\AccessControl\Application\AccessControl\User\Security\AccessToken;
use Fight\AccessControl\Application\AccessControl\User\Security\TokenSet;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshCredential;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionId;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * Tests browser cookie scope and expiry
 */
#[CoversClass(AccountCookies::class)]
final class AccountCookiesTest extends TestCase
{
    /**
     * Keeps ordinary cookies in the browser session and caps remembered cookies at absolute expiry
     */
    public function testOnlyPersistsRememberedRefresh(): void
    {
        $cookies = new AccountCookies();
        $now = new DateTimeImmutable('2026-12-02T12:00:00Z');
        $deadline = new DateTimeImmutable('2026-12-03T12:00:00Z');

        $ordinary = $cookies->refresh(self::tokens($deadline, false), $now);
        $remembered = $cookies->refresh(self::tokens($deadline, true), $now);

        self::assertSame(0, $ordinary->getExpiresTime());
        self::assertSame(1796299200, $remembered->getExpiresTime());
        self::assertSame(str_repeat('a', 64), $remembered->getValue());
        self::assertScope($remembered, '__Secure-symfony_account_refresh');
    }

    /**
     * Refuses an expired authoritative deadline instead of issuing a fresh browser cookie
     */
    public function testRejectsExpiredRefresh(): void
    {
        $now = new DateTimeImmutable('2026-12-02T12:00:00Z');
        $this->expectException(LogicException::class);

        new AccountCookies()->refresh(self::tokens($now, false), $now);
    }

    /**
     * Deletes the same scoped credentials and produces only a session nonce
     */
    public function testUsesMatchingScopeForNonceAndDeletion(): void
    {
        $cookies = new AccountCookies();
        $nonce = $cookies->newNonce();
        [$refresh, $csrf] = $cookies->expired();

        self::assertScope($nonce, '__Secure-symfony_account_csrf');
        self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', (string) $nonce->getValue());
        self::assertSame(0, $nonce->getExpiresTime());
        self::assertScope($refresh, '__Secure-symfony_account_refresh');
        self::assertScope($csrf, '__Secure-symfony_account_csrf');
        self::assertTrue($refresh->isCleared());
        self::assertTrue($csrf->isCleared());
    }

    /**
     * Asserts the same security attributes apply to issuance and deletion
     */
    private static function assertScope(Cookie $cookie, string $name): void
    {
        self::assertSame($name, $cookie->getName());
        self::assertSame('/api/v1/auth', $cookie->getPath());
        self::assertNull($cookie->getDomain());
        self::assertTrue($cookie->isSecure());
        self::assertTrue($cookie->isHttpOnly());
        self::assertSame(Cookie::SAMESITE_STRICT, $cookie->getSameSite());
    }

    /**
     * Creates synthetic package token output without authenticating a user
     */
    private static function tokens(DateTimeImmutable $deadline, bool $remembered): TokenSet
    {
        return new TokenSet(
            UserId::generate(),
            RefreshSessionId::generate(),
            RefreshCredential::fromString(str_repeat('a', 64)),
            $deadline,
            $remembered,
            AccessToken::fromString('header.payload.signature'),
            new DateTimeImmutable('2026-12-02T12:05:00Z')
        );
    }
}
