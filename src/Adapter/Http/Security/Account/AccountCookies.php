<?php

declare(strict_types=1);

namespace App\Adapter\Http\Security\Account;

use DateInterval;
use DateTimeImmutable;
use Fight\AccessControl\Application\AccessControl\User\Security\TokenSet;
use LogicException;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;

/**
 * Class AccountCookies
 *
 * Maps account session credentials to fixed, host-only authentication cookies.
 */
final class AccountCookies
{
    public const string NONCE = '__Secure-symfony_account_csrf';

    private const string REFRESH = '__Secure-symfony_account_refresh';

    /**
     * Issues the refresh cookie without extending the authoritative session lifetime
     */
    public function refresh(#[SensitiveParameter] TokenSet $tokens, DateTimeImmutable $now): Cookie
    {
        $deadline = $tokens->getRefreshExpiresAt();
        $maximum = $now->add(new DateInterval($tokens->isRemembered() ? 'P1Y' : 'P2D'));
        if ($deadline <= $now || $deadline > $maximum) {
            throw new LogicException('Invalid account cookie lifetime.');
        }

        return $this->cookie(
            self::REFRESH,
            $tokens->getRefreshCredential()->toString(),
            $tokens->isRemembered() ? $deadline->getTimestamp() : 0
        );
    }

    /**
     * Reads one exact raw refresh cookie after mutation admission
     */
    public function credential(Request $request): ?string
    {
        $raw = $request->headers->get('Cookie', '');
        $name = preg_quote(self::REFRESH, '/');
        if (
            preg_match_all('/(?:\A|;)[ \t]*'.$name.'(?:[ \t]*=([^;]*))?(?=;|\z)/', $raw, $values) !== 1
            || preg_match('/\A[0-9a-f]{64}\z/', $values[1][0]) !== 1
        ) {
            return null;
        }

        return $values[1][0];
    }

    /**
     * Issues a new browser-session nonce without retaining its value on the server
     */
    public function newNonce(): Cookie
    {
        return $this->cookie(self::NONCE, bin2hex(random_bytes(32)), 0);
    }

    /**
     * Creates expired cookies with the same identities and attributes used at issuance
     *
     * @return list<Cookie>
     */
    public function expired(): array
    {
        return [$this->cookie(self::REFRESH, null, 1), $this->cookie(self::NONCE, null, 1)];
    }

    /**
     * Sets the same attributes for issuance and deletion
     */
    private function cookie(string $name, #[SensitiveParameter] ?string $value, int $expires): Cookie
    {
        return Cookie::create($name, $value, $expires, '/api/v1/auth', null, true, true, true, Cookie::SAMESITE_STRICT);
    }
}
