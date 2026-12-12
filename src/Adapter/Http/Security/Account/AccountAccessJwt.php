<?php

declare(strict_types=1);

namespace App\Adapter\Http\Security\Account;

use DateTimeImmutable;
use Fight\Common\Application\Auth\Security\TokenEncoder;

/**
 * Class AccountAccessJwt
 *
 * Adds the installation's access-token claims to the package-issued session authority
 */
final readonly class AccountAccessJwt implements TokenEncoder
{
    public const string AUDIENCE = 'symfony-account-api';

    /**
     * Constructs AccountAccessJwt
     */
    public function __construct(private TokenEncoder $encoder, private string $issuer)
    {
    }

    /**
     * @inheritDoc
     */
    public function encode(array $claims, DateTimeImmutable $expiration): string
    {
        return $this->encoder->encode([
            'iss' => $this->issuer,
            'aud' => self::AUDIENCE,
            'jti' => bin2hex(random_bytes(16)),
            'nbf' => $claims['iat']
        ] + $claims, $expiration);
    }
}
