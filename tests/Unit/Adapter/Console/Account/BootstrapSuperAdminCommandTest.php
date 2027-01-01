<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Console\Account;

use App\Adapter\Console\Account\BootstrapSuperAdminCommand;
use App\Adapter\Console\LocalCheckoutOrigin;
use Fight\AccessControl\Domain\AccessControl\Audit\SystemId;
use Fight\AccessControl\Domain\AccessControl\Bootstrap\Command\BootstrapSuperAdmin;
use Fight\AccessControl\Domain\AccessControl\Bootstrap\Exception\BootstrapCommitUncertainException;
use Fight\Common\Application\Error\Exception\StateConflict;
use Fight\Common\Application\Messaging\Command\SynchronousCommandBus;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Class BootstrapSuperAdminCommandTest
 */
#[CoversClass(BootstrapSuperAdminCommand::class)]
#[CoversClass(LocalCheckoutOrigin::class)]
final class BootstrapSuperAdminCommandTest extends TestCase
{
    private const string ORIGIN = 'https://test.localhost:18083';

    /**
     * Denies before dispatch unless the local installation, confirmation and address are valid
     */
    #[DataProvider('denials')]
    public function testRefusesBeforeDispatch(
        bool $confirmed,
        string $environment,
        ?string $origin,
        string $email,
        int $code,
        ?string $message,
        int $verbosity = OutputInterface::VERBOSITY_NORMAL
    ): void {
        $bus = $this->createMock(SynchronousCommandBus::class);
        $bus->expects($this->never())->method('execute');
        $test = new CommandTester(
            new BootstrapSuperAdminCommand($bus, SystemId::generate(), $environment, $origin, self::ORIGIN)
        );
        self::assertSame(
            $code,
            $test->execute(['email' => $email, '--confirm' => $confirmed], ['verbosity' => $verbosity])
        );
        if ($message === null) {
            self::assertSame('', $test->getDisplay());
        } else {
            self::assertStringContainsString($message, $test->getDisplay());
        }

        self::assertStringNotContainsString('Bootstrap User ID', $test->getDisplay());
        self::assertStringNotContainsString($email, $test->getDisplay());
    }

    /**
     * Exercised operator admission and bounded address cases
     *
     * @return iterable<array{bool, string, ?string, string, int, ?string, 6?: int}>
     */
    public static function denials(): iterable
    {
        yield 'silent output' => [
            true, 'local', self::ORIGIN, 'first@example.test', Command::INVALID, null,
            OutputInterface::VERBOSITY_SILENT
        ];
        yield 'unconfirmed' => [
            false, 'local', self::ORIGIN, 'first@example.test', Command::INVALID, 'requires --confirm'
        ];
        yield 'production' => [true, 'prod', self::ORIGIN, 'first@example.test', Command::FAILURE, 'verified local'];
        yield 'origin mismatch' => [true, 'local', null, 'first@example.test', Command::FAILURE, 'verified local'];
        yield 'address too long' => [
            true, 'local', self::ORIGIN, str_repeat('x', 255), Command::INVALID, 'Enter a valid email address'
        ];
        yield 'invalid address' => [
            true, 'local', self::ORIGIN, 'not-an-address', Command::INVALID, 'Enter a valid email address'
        ];
    }

    /**
     * Exposes the same safe attempt identity before dispatch for every outcome
     */
    #[DataProvider('outcomes')]
    public function testRetainsIdentityThroughDispatch(
        string $operation,
        int $exit,
        string $message,
        int $verbosity = OutputInterface::VERBOSITY_NORMAL
    ): void {
        $actor = SystemId::generate();
        $bus = $this->createMock(SynchronousCommandBus::class);
        $test = new CommandTester(
            new BootstrapSuperAdminCommand($bus, $actor, 'local', self::ORIGIN, self::ORIGIN)
        );
        $bus->expects($this->once())->method('execute')->willReturnCallback(
            static function (BootstrapSuperAdmin $command) use ($actor, $test, $operation): void {
                self::assertSame($actor, $command->getSystemId());
                self::assertSame('first.admin@example.test', $command->getEmail()->toString());
                self::assertStringContainsString($command->getUserId()->toString(), $test->getDisplay());
                match ($operation) {
                    'conflict' => throw new StateConflict('private diagnostic'),
                    'uncertain' => throw new BootstrapCommitUncertainException($command->getUserId()),
                    'failed' => throw new RuntimeException('private diagnostic'),
                    default => null
                };
            }
        );
        self::assertSame(
            $exit,
            $test->execute(['email' => 'First.Admin@Example.TEST', '--confirm' => true], ['verbosity' => $verbosity])
        );
        self::assertStringContainsString($message, $test->getDisplay());
        self::assertStringNotContainsStringIgnoringCase('example.test', $test->getDisplay());
        self::assertStringNotContainsString('private diagnostic', $test->getDisplay());
    }

    /**
     * Supplies safe messages for expected package outcomes
     *
     * @return iterable<array{string, int, string, 3?: int}>
     */
    public static function outcomes(): iterable
    {
        yield 'committed' => ['success', Command::SUCCESS, 'Pending Super Admin prepared'];
        yield 'refused' => ['conflict', Command::FAILURE, 'Bootstrap setup is closed.'];
        yield 'uncertain' => ['uncertain', Command::FAILURE, 'may have committed'];
        yield 'quiet uncertainty' => [
            'uncertain', Command::FAILURE, 'may have committed', OutputInterface::VERBOSITY_QUIET
        ];
        yield 'rolled back' => ['failed', Command::FAILURE, 'did not commit'];
    }
}
