<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Console\Account;

use App\Adapter\Account\AccountOrigin;
use App\Adapter\Console\Account\DeliverAccountCredentialsCommand;
use App\Adapter\Console\LocalCheckoutOrigin;
use DateTimeImmutable;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationDeliveryId;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationGrantRepository;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Command\DeliverUserInvitation;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Command\ExpireInvitationDelivery;
use Fight\AccessControl\Domain\AccessControl\Audit\SystemId;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\CredentialDeliveryStatus;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\DueCredentialDelivery;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\ExpiredCredentialDelivery;
use Fight\AccessControl\Domain\AccessControl\EmailChangeGrant\EmailChangeDeliveryId;
use Fight\AccessControl\Domain\AccessControl\EmailChangeGrant\EmailChangeGrantId;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\Command\DeliverPasswordReset;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\Command\ExpirePasswordResetDelivery;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\PasswordResetDeliveryId;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\PasswordResetGrantRepository;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Application\Messaging\Command\CommandBus;
use Fight\Common\Domain\Messaging\Command\Command;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Tests bounded discovery and exact work dispatch through the Console
 */
#[CoversClass(AccountOrigin::class)]
#[CoversClass(DeliverAccountCredentialsCommand::class)]
#[CoversClass(LocalCheckoutOrigin::class)]
final class DeliverAccountCredentialsCommandTest extends TestCase
{
    private const string ORIGIN = 'https://worker.localhost:18483';

    private const string DEPLOYMENT_ORIGIN = 'https://accounts.example.test';

    /**
     * Rejects an unverified origin before looking up work
     */
    #[DataProvider('unverifiedOrigins')]
    public function testUnverifiedOriginStopsBeforeDiscovery(
        ?string $origin,
        ?string $verified,
        ?string $deployment = null
    ): void {
        $invitations = $this->createMock(ActivationGrantRepository::class);
        $invitations->expects($this->never())->method('findExpired');
        $invitations->expects($this->never())->method('findDue');
        $bus = $this->createMock(CommandBus::class);
        $bus->expects($this->never())->method('execute');
        $tester = new CommandTester(new DeliverAccountCredentialsCommand(
            $invitations,
            $this->createStub(PasswordResetGrantRepository::class),
            $bus,
            $this->createStub(Clock::class),
            $origin,
            $verified,
            $deployment
        ));

        self::assertSame(1, $tester->execute([]));
        self::assertStringContainsString('matching ACCOUNT_DELIVERY_ORIGIN', $tester->getDisplay());
    }

    /**
     * Supplies absent, mismatched and malformed origins
     *
     * @return iterable<array{?string, ?string, 2?: ?string}>
     */
    public static function unverifiedOrigins(): iterable
    {
        yield 'missing origin' => [null, self::ORIGIN];
        yield 'no verified listener' => [self::ORIGIN, null];
        yield 'no origin configuration' => [null, '', null];
        yield 'no deployment approval' => [self::DEPLOYMENT_ORIGIN, ''];
        yield 'different deployment approval' => [self::DEPLOYMENT_ORIGIN, '', 'https://other.example.test'];
        yield 'invalid deployment origin' => ['http://accounts.example.test', '', 'http://accounts.example.test'];
        yield 'checkout binding takes precedence' => [self::DEPLOYMENT_ORIGIN, self::ORIGIN, self::DEPLOYMENT_ORIGIN];
        yield 'different listener' => ['https://peer.localhost:18483', self::ORIGIN];
        yield 'invalid binding' => ['http://worker.localhost:18483', 'http://worker.localhost:18483'];
        yield 'privileged port' => ['https://worker.localhost:1000', 'https://worker.localhost:1000'];
        yield 'invalid port' => ['https://worker.localhost:65536', 'https://worker.localhost:65536'];
        yield 'explicit Fight port' => ['https://local.example.test:8443', 'https://local.example.test:8443'];
        yield 'different Fight binding' => ['https://local.example.test', 'https://local.other.test'];
        $oversize = 'https://task-00027-0123456789.local.'.str_repeat(str_repeat('a', 63).'.', 3).str_repeat('b', 34);
        yield 'oversized Fight host' => [$oversize, $oversize];
    }

    /**
     * Tests that one batch expires and attempts each family without claiming successful delivery
     */
    #[DataProvider('verifiedOrigins')]
    public function testDispatchesOnlyExactBoundedWork(string $origin, ?string $deployment = null): void
    {
        $at = new DateTimeImmutable('2026-12-02T12:00:00Z');
        $owner = UserId::generate();
        $inviteExpiry = ActivationDeliveryId::generate();
        $resetExpiry = PasswordResetDeliveryId::generate();
        $inviteDue = ActivationDeliveryId::generate();
        $resetDue = PasswordResetDeliveryId::generate();
        $pending = CredentialDeliveryStatus::PENDING;
        $invitations = $this->createMock(ActivationGrantRepository::class);
        $invitations->expects($this->once())->method('findExpired')->with($at, 25)->willReturn([
            new ExpiredCredentialDelivery('activation', $inviteExpiry, $owner, null, $at, 0, $pending)
        ]);
        $invitations->expects($this->once())->method('findDue')->with($at, 25)->willReturn([
            new DueCredentialDelivery('activation', $inviteDue, $owner, $at, 0, $pending)
        ]);
        $resets = $this->createMock(PasswordResetGrantRepository::class);
        $resets->expects($this->once())->method('findExpired')->with($at, 25)->willReturn([
            new ExpiredCredentialDelivery('password_reset', $resetExpiry, $owner, null, $at, 0, $pending)
        ]);
        $resets->expects($this->once())->method('findDue')->with($at, 25)->willReturn([
            new DueCredentialDelivery('password_reset', $resetDue, $owner, $at, 0, $pending)
        ]);
        $clock = $this->createStub(Clock::class);
        $clock->method('now')->willReturn($at);
        $bus = $this->createMock(CommandBus::class);
        $commands = [];
        $bus->expects($this->exactly(4))->method('execute')->willReturnCallback(
            static function (Command $command) use (&$commands): void {
                $commands[] = $command;
            }
        );
        $tester = new CommandTester(new DeliverAccountCredentialsCommand(
            $invitations,
            $resets,
            $bus,
            $clock,
            $origin,
            $deployment === null ? $origin : '',
            $deployment
        ));

        self::assertSame(0, $tester->execute([]));
        [$expiry, $delivery, $reset, $resetDelivery] = $commands;
        self::assertInstanceOf(ExpireInvitationDelivery::class, $expiry);
        self::assertSame($inviteExpiry, $expiry->getActivationDeliveryId());
        self::assertSame($at, $expiry->getOccurredAt());
        self::assertInstanceOf(DeliverUserInvitation::class, $delivery);
        self::assertSame($inviteDue, $delivery->getActivationDeliveryId());
        self::assertInstanceOf(ExpirePasswordResetDelivery::class, $reset);
        self::assertSame($resetExpiry, $reset->getPasswordResetDeliveryId());
        self::assertSame($at, $reset->getOccurredAt());
        self::assertInstanceOf(DeliverPasswordReset::class, $resetDelivery);
        self::assertSame($resetDue, $resetDelivery->getPasswordResetDeliveryId());
        foreach ([$expiry, $delivery, $reset, $resetDelivery] as $dispatched) {
            self::assertSame($owner, $dispatched->getUserId());
            self::assertInstanceOf(SystemId::class, $dispatched->getActorId());
        }

        self::assertStringContainsString('Dispatched 4 account delivery operations.', $tester->getDisplay());
    }

    /**
     * Supplies verified checkout and explicitly configured deployment origins
     *
     * @return iterable<array{string, 1?: string}>
     */
    public static function verifiedOrigins(): iterable
    {
        yield 'loopback' => [self::ORIGIN];
        yield 'deployment' => [self::DEPLOYMENT_ORIGIN, self::DEPLOYMENT_ORIGIN];
        yield 'Fight primary' => ['https://local.example.test'];
        yield 'Fight TASK at DNS limit' => [
            'https://task-00027-0123456789.local.'.str_repeat(str_repeat('a', 63).'.', 3).str_repeat('b', 33)
        ];
    }

    /**
     * Tests that the worker never dispatches out-of-scope delivery
     */
    #[DataProvider('discoveryKinds')]
    public function testUnexpectedPurposeIsNotDispatched(bool $expired): void
    {
        $at = new DateTimeImmutable('2026-12-02T12:00:00Z');
        $id = EmailChangeDeliveryId::generate();
        $user = UserId::generate();
        $pending = CredentialDeliveryStatus::PENDING;
        $invitations = $this->createStub(ActivationGrantRepository::class);
        $invitations->method('findExpired')->willReturn($expired ? [new ExpiredCredentialDelivery(
            'email_change',
            $id,
            $user,
            EmailChangeGrantId::generate(),
            $at,
            0,
            $pending
        )] : []);
        $invitations->method('findDue')->willReturn($expired ? [] : [new DueCredentialDelivery(
            'email_change',
            $id,
            $user,
            $at,
            0,
            $pending
        )]);
        $clock = $this->createStub(Clock::class);
        $clock->method('now')->willReturn($at);
        $bus = $this->createMock(CommandBus::class);
        $bus->expects($this->never())->method('execute');
        $tester = new CommandTester(new DeliverAccountCredentialsCommand(
            $invitations,
            $this->createStub(PasswordResetGrantRepository::class),
            $bus,
            $clock,
            self::ORIGIN,
            self::ORIGIN,
            null
        ));

        self::assertSame(1, $tester->execute([]));
        self::assertStringNotContainsString($id->toString(), $tester->getDisplay());
    }

    /**
     * Supplies both advisory discoveries
     *
     * @return iterable<array{bool}>
     */
    public static function discoveryKinds(): iterable
    {
        yield 'expired' => [true];
        yield 'due' => [false];
    }

    /**
     * Tests that uncertain dispatch stops the batch and never prints diagnostics or retries
     */
    public function testUncertainDispatchStopsWithoutDisplayingException(): void
    {
        $at = new DateTimeImmutable('2026-12-02T12:00:00Z');
        $invitations = $this->createStub(ActivationGrantRepository::class);
        $invitations->method('findDue')->willReturn([new DueCredentialDelivery(
            'activation',
            ActivationDeliveryId::generate(),
            UserId::generate(),
            $at,
            0,
            CredentialDeliveryStatus::PENDING
        )]);
        $resets = $this->createMock(PasswordResetGrantRepository::class);
        $resets->expects($this->never())->method('findDue');
        $clock = $this->createStub(Clock::class);
        $clock->method('now')->willReturn($at);
        $bus = $this->createMock(CommandBus::class);
        $bus->expects($this->once())->method('execute')->willThrowException(new RuntimeException('private diagnostic'));
        $tester = new CommandTester(new DeliverAccountCredentialsCommand(
            $invitations,
            $resets,
            $bus,
            $clock,
            self::ORIGIN,
            self::ORIGIN,
            null
        ));

        self::assertSame(1, $tester->execute([], ['verbosity' => 256]));
        self::assertStringContainsString('Check persisted status', $tester->getDisplay());
        self::assertStringNotContainsString('private diagnostic', $tester->getDisplay());
    }
}
