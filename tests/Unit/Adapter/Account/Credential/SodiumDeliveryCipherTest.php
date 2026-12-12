<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Account\Credential;

use App\Adapter\Account\Credential\SodiumDeliveryCipher;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\EncryptedCredentialMaterial;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Verifies recovery of sealed local credentials only under the original key and purpose
 */
#[CoversClass(SodiumDeliveryCipher::class)]
final class SodiumDeliveryCipherTest extends TestCase
{
    /**
     * Recovers material in a fresh worker without reusing an envelope for the same plaintext
     */
    public function testRecoversAcrossWorkers(): void
    {
        $key = bin2hex(random_bytes(32));
        $issuer = new SodiumDeliveryCipher($key, 'activation');
        $worker = new SodiumDeliveryCipher($key, 'activation');
        $fixture = 'synthetic issuance material';
        $sealed = $issuer->encrypt($fixture);

        self::assertNotSame($sealed, $issuer->encrypt($fixture));
        self::assertSame($fixture, $worker->decrypt(EncryptedCredentialMaterial::fromString($sealed)));
    }

    /**
     * Rejects a key of the wrong size before sealing anything
     */
    public function testRejectsInvalidKey(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new SodiumDeliveryCipher('invalid', 'activation');
    }

    /**
     * Refuses malformed stored data with a safe error
     */
    public function testRejectsMalformedEnvelope(): void
    {
        $cipher = new SodiumDeliveryCipher(bin2hex(random_bytes(32)), 'activation');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Account delivery material could not be opened.');

        $cipher->decrypt(EncryptedCredentialMaterial::fromString('not an envelope'));
    }

    /**
     * Refuses material copied from a different delivery purpose
     */
    public function testRejectsCrossPurposeMaterial(): void
    {
        $key = bin2hex(random_bytes(32));
        $issuer = new SodiumDeliveryCipher($key, 'activation');
        $worker = new SodiumDeliveryCipher($key, 'password_reset');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Account delivery material could not be opened.');

        $worker->decrypt(EncryptedCredentialMaterial::fromString($issuer->encrypt('synthetic issuance material')));
    }

    /**
     * Refuses existing material when the deployment's private key is lost
     */
    public function testRejectsAnotherKey(): void
    {
        $issuer = new SodiumDeliveryCipher(bin2hex(random_bytes(32)), 'password_reset');
        $worker = new SodiumDeliveryCipher(bin2hex(random_bytes(32)), 'password_reset');

        $this->expectException(RuntimeException::class);

        $worker->decrypt(EncryptedCredentialMaterial::fromString($issuer->encrypt('synthetic issuance material')));
    }
}
