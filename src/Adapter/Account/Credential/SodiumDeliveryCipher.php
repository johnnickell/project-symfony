<?php

declare(strict_types=1);

namespace App\Adapter\Account\Credential;

use Fight\AccessControl\Application\AccessControl\ActivationGrant\Service\InvitationDeliveryCipher;
use Fight\AccessControl\Application\AccessControl\PasswordResetGrant\Service\PasswordResetDeliveryCipher;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\EncryptedCredentialMaterial;
use InvalidArgumentException;
use RuntimeException;
use SensitiveParameter;
use SensitiveParameterValue;

/**
 * Class SodiumDeliveryCipher
 *
 * Seals local invitation and password reset material for its own delivery purpose.
 */
final readonly class SodiumDeliveryCipher implements InvitationDeliveryCipher, PasswordResetDeliveryCipher
{
    private SensitiveParameterValue $key;

    /**
     * Constructs SodiumDeliveryCipher
     *
     * @phpstan-param 'activation'|'password_reset' $purpose
     */
    public function __construct(#[SensitiveParameter] string $keyHex, private string $purpose)
    {
        if (preg_match('/\A[0-9a-f]{64}\z/', $keyHex) !== 1) {
            throw new InvalidArgumentException('Account delivery requires a private 32-byte key in lowercase hex.');
        }

        $this->key = new SensitiveParameterValue(sodium_hex2bin($keyHex));
    }

    /**
     * @inheritDoc
     */
    public function encrypt(#[SensitiveParameter] string $plaintext): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $sealed = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(
            $plaintext,
            'symfony-account-delivery-v1:'.$this->purpose,
            $nonce,
            $this->privateKey()
        );

        return base64_encode($nonce.$sealed);
    }

    /**
     * @inheritDoc
     */
    public function decrypt(EncryptedCredentialMaterial $encryptedMaterial): string
    {
        $envelope = base64_decode($encryptedMaterial->reveal(), true);
        $nonceLength = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
        $minimumLength = $nonceLength + SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES;
        if ($envelope === false || strlen($envelope) < $minimumLength) {
            throw new RuntimeException('Account delivery material could not be opened.');
        }

        $plaintext = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
            substr($envelope, $nonceLength),
            'symfony-account-delivery-v1:'.$this->purpose,
            substr($envelope, 0, $nonceLength),
            $this->privateKey()
        );
        if ($plaintext === false) {
            throw new RuntimeException('Account delivery material could not be opened.');
        }

        return $plaintext;
    }

    /**
     * Reads the validated private key without exposing it in object diagnostics
     */
    private function privateKey(): string
    {
        /** @var string $key */
        $key = $this->key->getValue();

        return $key;
    }
}
