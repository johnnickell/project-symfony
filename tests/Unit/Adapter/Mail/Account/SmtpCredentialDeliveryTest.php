<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Mail\Account;

use App\Adapter\Account\AccountOrigin;
use App\Adapter\Mail\Account\SmtpCredentialDelivery;
use DateTimeImmutable;
use Fight\AccessControl\Application\AccessControl\CredentialDelivery\Service\CredentialDeliveryInvocation;
use Fight\AccessControl\Application\AccessControl\CredentialDelivery\Service\CredentialDeliveryOutcome;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationCredential;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationGrant;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationGrantRepository;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationOrigin;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\PasswordResetCredential;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\PasswordResetGrant;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\PasswordResetGrantRepository;
use Fight\AccessControl\Domain\AccessControl\User\RecoveryAuthority;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Symfony\Component\Mime\Email;

/**
 * Class SmtpCredentialDeliveryTest
 */
#[CoversClass(AccountOrigin::class)]
#[CoversClass(SmtpCredentialDelivery::class)]
final class SmtpCredentialDeliveryTest extends TestCase
{
    /**
     * Renders a same-origin fragment and stable message identity for permitted journeys
     */
    #[DataProvider('journeys')]
    public function testCapturesOnlyFragmentLinks(string $purpose, string $path, string $httpsOrigin): void
    {
        $userId = UserId::generate();
        $email = EmailAddress::fromString('Synthetic@Example.TEST');
        $now = new DateTimeImmutable('2026-12-02T12:00:00Z');
        $expires = $now->modify('+5 minutes');
        $invites = $this->createStub(ActivationGrantRepository::class);
        $resets = $this->createStub(PasswordResetGrantRepository::class);
        $credential = 'synthetic+&%?!';
        $origin = null;
        if ($purpose === 'activation') {
            $origin = ActivationOrigin::PRIVATE_INVITATION;
            $grant = ActivationGrant::issue(
                $origin,
                $userId,
                ActivationCredential::fromString($credential),
                $now,
                $expires,
                $email,
                'fixture ciphertext'
            );
            $invites->method('getByDeliveryId')->willReturn($grant);
        } else {
            $grant = PasswordResetGrant::issue(
                $userId,
                PasswordResetCredential::fromString($credential),
                $now,
                $expires,
                $email,
                'fixture ciphertext',
                new RecoveryAuthority(1, 0)
            );
            $resets->method('getByDeliveryId')->willReturn($grant);
        }

        $deliveryId = $grant->getDelivery()->getId()->toString();
        $transport = $this->getMockBuilder(SmtpTransport::class)->onlyMethods(['send'])->getMock();
        $sent = $this->createStub(SentMessage::class);
        $messages = [];
        $transport->expects($this->exactly(2))->method('send')->willReturnCallback(
            static function (Email $message) use (&$messages, $sent): SentMessage {
                $messages[] = $message;

                return $sent;
            }
        );
        $provider = new SmtpCredentialDelivery(
            static fn(): SmtpTransport => $transport,
            $invites,
            $resets,
            $httpsOrigin,
            'notifications@sender.example.test'
        );
        $invocation = new CredentialDeliveryInvocation($purpose, $deliveryId, $email, $credential, $origin);
        self::assertSame(CredentialDeliveryOutcome::DELIVERED, $provider->deliver($invocation));
        self::assertSame(CredentialDeliveryOutcome::DELIVERED, $provider->deliver($invocation));
        foreach ($messages as $message) {
            self::assertSame('notifications@sender.example.test', $message->getFrom()[0]->getAddress());
            self::assertSame('synthetic@example.test', $message->getTo()[0]->getAddress());
            self::assertSame(
                [$purpose.'.'.$deliveryId.'@symfony.invalid'],
                $message->getHeaders()->get('Message-ID')?->getBody()
            );
            $url = sprintf(
                '%s%s#user_id=%s&credential=synthetic%%2B%%26%%25%%3F%%21',
                $httpsOrigin,
                $path,
                $userId->toString()
            );
            self::assertSame($url."\n", $message->getTextBody());
        }
    }

    /**
     * Supplies the shared client's two local mail landing paths
     *
     * @return iterable<array{string, string, string}>
     */
    public static function journeys(): iterable
    {
        yield ['activation', '/activate', 'https://symfony.example.test:8443'];
        yield ['password_reset', '/reset-password/complete', 'https://symfony.example.test:8443'];
        yield 'Fight TASK at DNS limit' => [
            'activation',
            '/activate',
            'https://task-00027-0123456789.local.'.str_repeat(str_repeat('a', 63).'.', 3).str_repeat('b', 33)
        ];
    }

    /**
     * Never invokes local SMTP for excluded purposes or absent delivery identities
     */
    public function testUnsupportedAndMissingDeliveriesDoNotSend(): void
    {
        $transport = $this->createMock(SmtpTransport::class);
        $transport->expects($this->never())->method('send');
        $provider = $this->provider($transport);
        $email = EmailAddress::fromString('synthetic@example.test');
        $id = UserId::generate()->toString();
        self::assertSame(CredentialDeliveryOutcome::PERMANENT_FAILURE, $provider->deliver(
            new CredentialDeliveryInvocation('activation', $id, $email, 'fixture', ActivationOrigin::REGISTRATION)
        ));
        self::assertSame(CredentialDeliveryOutcome::PERMANENT_FAILURE, $provider->deliver(
            new CredentialDeliveryInvocation('email_change', $id, $email, 'fixture', null)
        ));
        self::assertSame(CredentialDeliveryOutcome::RETRYABLE_FAILURE, $provider->deliver(
            new CredentialDeliveryInvocation('password_reset', $id, $email, 'fixture', null)
        ));
    }

    /**
     * Treats an unaccepted message or failed SMTP operation as a safe retryable outcome
     */
    public function testUncertainCaptureDoesNotReportSuccess(): void
    {
        $transport = $this->getMockBuilder(SmtpTransport::class)->onlyMethods(['send'])->getMock();
        $transport->expects($this->exactly(2))->method('send')->willReturnOnConsecutiveCalls(
            null,
            $this->throwException(new TransportException('private SMTP diagnostic'))
        );
        $userId = UserId::generate();
        $email = EmailAddress::fromString('synthetic@example.test');
        $at = new DateTimeImmutable('2026-12-02T12:00:00Z');
        $grant = ActivationGrant::issue(
            ActivationOrigin::PRIVATE_INVITATION,
            $userId,
            ActivationCredential::fromString('fixture'),
            $at,
            $at->modify('+5 minutes'),
            $email,
            'fixture ciphertext'
        );
        $grants = $this->createStub(ActivationGrantRepository::class);
        $grants->method('getByDeliveryId')->willReturn($grant);
        $provider = $this->provider($transport, $grants);
        $invocation = new CredentialDeliveryInvocation(
            'activation',
            $grant->getDelivery()->getId()->toString(),
            $email,
            'fixture',
            ActivationOrigin::PRIVATE_INVITATION
        );
        self::assertSame(CredentialDeliveryOutcome::RETRYABLE_FAILURE, $provider->deliver($invocation));
        self::assertSame(CredentialDeliveryOutcome::RETRYABLE_FAILURE, $provider->deliver($invocation));
    }

    /**
     * Refuses an origin with insecure transport, a path, or an invalid port
     */
    #[DataProvider('invalidOrigins')]
    public function testInvalidOriginIsRejected(string $origin): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->provider($this->createStub(SmtpTransport::class), origin: $origin);
    }

    /**
     * Supplies origins unable to name the canonical local account host
     *
     * @return iterable<array{string}>
     */
    public static function invalidOrigins(): iterable
    {
        yield ['http://symfony.example.test'];
        yield ['https://symfony.example.test/path'];
        yield ['https://symfony.example.test:99999'];
        yield ['https://symfony.example.test:443'];
        yield ['https://task-00027-0123456789.local.'.str_repeat(str_repeat('a', 63).'.', 3).str_repeat('b', 34)];
    }

    /**
     * Creates the SMTP adapter with isolated storage and transport collaborators
     */
    private function provider(
        SmtpTransport $transport,
        ?ActivationGrantRepository $grants = null,
        string $origin = 'https://symfony.example.test'
    ): SmtpCredentialDelivery {
        return new SmtpCredentialDelivery(
            static fn(): SmtpTransport => $transport,
            $grants ?? $this->createStub(ActivationGrantRepository::class),
            $this->createStub(PasswordResetGrantRepository::class),
            $origin,
            'notifications@sender.example.test'
        );
    }
}
