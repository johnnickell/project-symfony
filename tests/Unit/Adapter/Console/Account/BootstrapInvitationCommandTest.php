<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Console\Account;

use App\Adapter\Console\Account\BootstrapInvitationCommand;
use App\Adapter\Console\LocalCheckoutOrigin;
use App\Adapter\Persistence\Access\AccountCatalogWriteLock;
use App\Adapter\Persistence\Repository\Access\DbalBootstrapEvidenceRepository;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationDeliveryId;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationOrigin;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Command\ResendInvitationDelivery;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Command\RetryInvitationDelivery;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Query\FindInvitationDeliveryStatus;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Query\InvitationDeliveryStatusView;
use Fight\AccessControl\Domain\AccessControl\Audit\SystemId;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\CredentialDeliveryStatus;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\Query\CredentialDeliveryAbsent;
use Fight\AccessControl\Domain\AccessControl\User\Query\GetUserById;
use Fight\AccessControl\Domain\AccessControl\User\Query\UserView;
use Fight\AccessControl\Domain\AccessControl\User\User;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Application\Error\Exception\ResourceNotFound;
use Fight\Common\Application\Messaging\Command\SynchronousCommandBus;
use Fight\Common\Application\Messaging\Query\QueryBus;
use Fight\Common\Domain\Messaging\Query\Query;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Class BootstrapInvitationCommandTest
 */
#[CoversClass(BootstrapInvitationCommand::class)]
#[CoversClass(DbalBootstrapEvidenceRepository::class)]
#[CoversClass(AccountCatalogWriteLock::class)]
#[CoversClass(LocalCheckoutOrigin::class)]
final class BootstrapInvitationCommandTest extends TestCase
{
    private const string ORIGIN = 'https://test.localhost:18083';

    /**
     * Requires local Console and one confirmed recovery operation with exact IDs
     *
     * @phpstan-param array<string, string|bool> $options
     */
    #[DataProvider('denials')]
    public function testAdmission(
        string $env,
        array $options,
        int $exit,
        ?string $message,
        int $verbosity = OutputInterface::VERBOSITY_QUIET
    ): void {
        $user = UserId::generate();
        $database = $this->createMock(Connection::class);
        $database->expects($this->never())->method('transactional');
        $test = new CommandTester(new BootstrapInvitationCommand(
            $this->createStub(QueryBus::class),
            $this->createStub(SynchronousCommandBus::class),
            new DbalBootstrapEvidenceRepository($database, ''),
            SystemId::generate(),
            $env,
            self::ORIGIN,
            self::ORIGIN
        ));

        self::assertSame(
            $exit,
            $test->execute($options + ['user-id' => $user->toString()], ['verbosity' => $verbosity])
        );
        if ($message === null) {
            self::assertSame('', $test->getDisplay());
        } else {
            self::assertStringContainsString($message, $test->getDisplay());
        }
    }

    /**
     * Supplies unsafe or incomplete operator intent
     *
     * @return iterable<array{string, array<string, string|bool>, int, ?string, 4?: int}>
     */
    public static function denials(): iterable
    {
        yield 'silent output' => [
            'local', [], Command::INVALID, null, OutputInterface::VERBOSITY_SILENT
        ];
        yield 'remote environment' => ['prod', [], Command::FAILURE, 'verified local'];
        yield 'unknown operation' => [
            'local', ['operation' => 'replace', 'delivery-id' => 'a', '--confirm' => true],
            Command::INVALID, 'retry|resend'
        ];
        yield 'unconfirmed' => ['local', ['operation' => 'retry', 'delivery-id' => 'a'], Command::INVALID, '--confirm'];
        yield 'missing delivery' => [
            'local', ['operation' => 'resend', '--confirm' => true], Command::INVALID, 'DELIVERY_ID'
        ];
        yield 'confirmation without operation' => ['local', ['--confirm' => true], Command::INVALID, 'retry|resend'];
        yield 'invalid delivery' => [
            'local', ['operation' => 'retry', 'delivery-id' => 'bad', '--confirm' => true],
            Command::INVALID, 'Supply valid'
        ];
    }

    /**
     * Uses guarded history and current queries without retargeting or disclosing private data
     */
    #[DataProvider('attempts')]
    public function testReconcilesExactAttempt(string $scenario, int $exit, string $message): void
    {
        $actor = SystemId::generate();
        $user = UserId::generate();
        $original = ActivationDeliveryId::generate();
        $current = ActivationDeliveryId::generate();
        $now = new DateTimeImmutable();
        $database = $this->createStub(Connection::class);
        $database->method('isTransactionActive')->willReturn(true);
        $database->method('transactional')->willReturnCallback(static fn(callable $read): mixed => $read());
        $hasReceipt = !str_starts_with($scenario, 'unverified');
        $database->method('fetchOne')->willReturn(1, $hasReceipt ? $original->toString() : false);
        $queries = $this->createMock(QueryBus::class);
        $userRemoved = in_array($scenario, ['user removed', 'unverified user removed'], true);
        $reads = match (true) {
            $scenario === 'unverified recovery' => 0,
            $userRemoved => 1,
            default => 2
        };
        $queries->expects($this->exactly($reads))->method('fetch')->willReturnCallback(
            static function (Query $query) use ($user, $now, $current, $scenario, $userRemoved): object {
                if ($query instanceof GetUserById) {
                    self::assertTrue($query->getUserId()->equals($user));
                    if ($userRemoved) {
                        throw new ResourceNotFound('private diagnostic');
                    }

                    $invited = User::invite($user, EmailAddress::fromString('secret@example.test'), $now);

                    return UserView::fromUser($invited);
                }

                self::assertInstanceOf(FindInvitationDeliveryStatus::class, $query);
                if ($scenario === 'absent') {
                    return new CredentialDeliveryAbsent();
                }

                $status = match ($scenario) {
                    'resend' => CredentialDeliveryStatus::PERMANENT_FAILURE,
                    default => CredentialDeliveryStatus::RETRY_PENDING
                };

                return new InvitationDeliveryStatusView(
                    $user,
                    $status,
                    $now->modify('+1 day'),
                    $current,
                    ActivationOrigin::PRIVATE_INVITATION,
                    bootstrap: $scenario !== 'unmarked'
                );
            }
        );
        $commands = $this->createMock(SynchronousCommandBus::class);
        $retry = $scenario === 'retry';
        $mutate = in_array($scenario, ['retry', 'resend', 'interrupted'], true);
        $commands->expects($mutate ? $this->once() : $this->never())->method('execute')->willReturnCallback(
            static function (RetryInvitationDelivery|ResendInvitationDelivery $command) use (
                $actor,
                $user,
                $current,
                $retry,
                $scenario
            ): void {
                $expected = $retry ? RetryInvitationDelivery::class : ResendInvitationDelivery::class;
                self::assertInstanceOf($expected, $command);
                self::assertSame($actor, $command->getActorId());
                self::assertTrue($command->getUserId()->equals($user));
                self::assertTrue($command->getExpectedActivationDeliveryId()?->equals($current));
                if ($scenario === 'interrupted') {
                    throw new RuntimeException('private diagnostic');
                }
            }
        );
        $command = new BootstrapInvitationCommand(
            $queries,
            $commands,
            new DbalBootstrapEvidenceRepository($database, ''),
            $actor,
            'local',
            self::ORIGIN,
            self::ORIGIN
        );
        $arguments = [BootstrapInvitationCommand::NAME, $user->toString()];
        if ($mutate || in_array($scenario, ['stale', 'unverified recovery'], true)) {
            $arguments[] = $retry ? 'retry' : 'resend';
            $arguments[] = ($scenario === 'stale' ? $original : $current)->toString();
            $arguments[] = '--confirm';
        }

        $output = new BufferedOutput(OutputInterface::VERBOSITY_QUIET);

        self::assertSame($exit, $command->run(new ArgvInput($arguments), $output));
        $displayedOutput = $output->fetch();
        self::assertStringContainsString($message, $displayedOutput);
        self::assertStringNotContainsString('secret@example.test', $displayedOutput);
        self::assertStringNotContainsString('private diagnostic', $displayedOutput);
        if ($hasReceipt) {
            self::assertStringContainsString($user->toString(), $displayedOutput);
            self::assertStringContainsString($original->toString(), $displayedOutput);
        } else {
            self::assertStringContainsString('Warning: No bootstrap receipt was found', $displayedOutput);
            self::assertStringNotContainsString('Bootstrap commit confirmed', $displayedOutput);
            self::assertStringNotContainsString('Original activation delivery ID:', $displayedOutput);
        }

        if (in_array($scenario, ['status', 'unverified'], true)) {
            self::assertStringContainsString('Current User state: pending_activation', $displayedOutput);
            self::assertStringContainsString('Current activation delivery ID: '.$current->toString(), $displayedOutput);
            self::assertStringContainsString('Current delivery status: retry_pending', $displayedOutput);
            self::assertStringContainsString(
                'Current expiry: '.$now->modify('+1 day')->format(DATE_ATOM),
                $displayedOutput
            );
        }

        if (in_array($scenario, ['absent', 'unmarked'], true)) {
            self::assertStringContainsString('Current User state: pending_activation', $displayedOutput);
            self::assertStringNotContainsString('Current activation delivery ID:', $displayedOutput);
        }
    }

    /**
     * Supplies retained-history, exact-generation and interrupted cases
     *
     * @return iterable<array{string, int, string}>
     */
    public static function attempts(): iterable
    {
        yield ['unverified', Command::FAILURE, 'The original commit is unverified'];
        yield ['unverified user removed', Command::FAILURE, 'No current bootstrap User'];
        yield ['unverified recovery', Command::FAILURE, 'recovery is blocked'];
        yield ['user removed', Command::SUCCESS, 'No current bootstrap User'];
        yield ['absent', Command::SUCCESS, 'No current bootstrap invitation'];
        yield ['unmarked', Command::SUCCESS, 'No current bootstrap invitation'];
        yield ['status', Command::SUCCESS, 'retry_pending'];
        yield ['stale', Command::FAILURE, 'recovery refused'];
        yield ['retry', Command::SUCCESS, 'recovery recorded'];
        yield ['resend', Command::SUCCESS, 'recovery recorded'];
        yield ['interrupted', Command::FAILURE, 'Inspect this same attempt before retrying.'];
    }
}
