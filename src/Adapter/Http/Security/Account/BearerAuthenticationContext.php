<?php

declare(strict_types=1);

namespace App\Adapter\Http\Security\Account;

use DateTimeImmutable;
use Fight\AccessControl\Application\AccessControl\Authorization\Service\AuthenticationContext;
use Fight\AccessControl\Application\AccessControl\Authorization\Service\AuthenticationContextProvider;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionId;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Application\Auth\Exception\TokenException;
use Fight\Common\Application\Auth\Security\TokenDecoder;
use Fight\Common\Application\Error\Exception\AuthenticationRequired;
use Fight\Common\Domain\Exception\DomainException;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Class BearerAuthenticationContext
 *
 * Verifies signed access claims from Symfony's current request
 */
final readonly class BearerAuthenticationContext implements AuthenticationContextProvider
{
    /**
     * Constructs BearerAuthenticationContext
     */
    public function __construct(
        private TokenDecoder $decoder,
        private Clock $clock,
        private RequestStack $requests,
        private string $issuer
    ) {
    }

    /**
     * @inheritDoc
     */
    public function getAuthenticationContext(): AuthenticationContext
    {
        $headers = $this->requests->getCurrentRequest()?->headers->all('Authorization') ?? [];
        if (
            count($headers) !== 1 || strlen($headers[0]) > 2048
            || preg_match('/\ABearer ([A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+)\z/i', $headers[0], $matches) !== 1
        ) {
            throw new AuthenticationRequired();
        }

        try {
            $claims = $this->decoder->decode($matches[1]);
        } catch (TokenException) {
            throw new AuthenticationRequired();
        }

        $now = $this->clock->now()->getTimestamp();
        $issued = $claims['iat'] ?? null;
        $expiry = $claims['exp'] ?? null;
        $notBefore = $claims['nbf'] ?? null;
        $id = $claims['jti'] ?? null;
        $version = $claims['auth_version'] ?? null;
        $user = $claims['sub'] ?? null;
        $session = $claims['sid'] ?? null;
        if (
            ($claims['type'] ?? null) !== 'access' || !$issued instanceof DateTimeImmutable
            || !$expiry instanceof DateTimeImmutable || $issued->getTimestamp() > $now
            || $expiry->getTimestamp() <= $now || $expiry->getTimestamp() - $issued->getTimestamp() !== 900
            || !$notBefore instanceof DateTimeImmutable || $notBefore->getTimestamp() !== $issued->getTimestamp()
            || ($claims['iss'] ?? null) !== $this->issuer || ($claims['aud'] ?? null) !== [AccountAccessJwt::AUDIENCE]
            || !is_string($id) || preg_match('/\A[a-f0-9]{32}\z/', $id) !== 1
            || !is_int($version) || $version < 1 || !is_string($user) || !is_string($session)
        ) {
            throw new AuthenticationRequired();
        }

        try {
            return new AuthenticationContext(
                UserId::fromString($user),
                RefreshSessionId::fromString($session),
                $version
            );
        } catch (DomainException) {
            throw new AuthenticationRequired();
        }
    }
}
