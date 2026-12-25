<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Console\Account;

use App\Adapter\Console\Account\BootstrapSuperAdminCommand;
use App\Adapter\Console\Account\LocalAccountOrigin;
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
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Class BootstrapSuperAdminCommandTest
 */
#[CoversClass(BootstrapSuperAdminCommand::class)]
#[CoversClass(LocalAccountOrigin::class)]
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
        ?string $email,
        int $code,
        string $message
    ): void {
        $bus = $this->createMock(SynchronousCommandBus::class);
        $bus->expects($this->never())->method('execute');
        $file = tempnam(sys_get_temp_dir(), 'bootstrap-');
        self::assertIsString($file);
        if ($email === null) {
            unlink($file);
        } else {
            file_put_contents($file, $email);
        }

        try {
            $test = new CommandTester(
                new BootstrapSuperAdminCommand($bus, SystemId::generate(), $file, $environment, $origin, self::ORIGIN)
            );
            self::assertSame($code, $test->execute(['--confirm' => $confirmed]));
            self::assertStringContainsString($message, $test->getDisplay());
            self::assertStringNotContainsString('Bootstrap User ID', $test->getDisplay());
        } finally {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    /**
     * Exercised operator admission and bounded address cases
     *
     * @return iterable<array{bool, string, ?string, ?string, int, string}>
     */
    public static function denials(): iterable
    {
        yield 'unconfirmed' => [false, 'local', self::ORIGIN, null, Command::INVALID, 'requires --confirm'];
        yield 'production' => [true, 'prod', self::ORIGIN, null, Command::FAILURE, 'verified local'];
        yield 'origin mismatch' => [true, 'local', null, null, Command::FAILURE, 'verified local'];
        yield 'missing file' => [true, 'local', self::ORIGIN, null, Command::FAILURE, 'unavailable'];
        yield 'file too long' => [true, 'local', self::ORIGIN, str_repeat('x', 256), Command::FAILURE, 'unavailable'];
        yield 'invalid address' => [true, 'local', self::ORIGIN, 'private diagnostic', Command::FAILURE, 'invalid'];
    }

    /**
     * Exposes the same safe attempt identity before dispatch for every outcome
     */
    #[DataProvider('outcomes')]
    public function testRetainsIdentityThroughDispatch(string $operation, int $exit, string $message): void
    {
        $actor = SystemId::generate();
        $bus = $this->createMock(SynchronousCommandBus::class);
        $file = tempnam(sys_get_temp_dir(), 'bootstrap-');
        self::assertIsString($file);
        file_put_contents($file, "  First.Admin@Example.TEST\n");

        try {
            $test = new CommandTester(
                new BootstrapSuperAdminCommand($bus, $actor, $file, 'local', self::ORIGIN, self::ORIGIN)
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
            self::assertSame($exit, $test->execute(['--confirm' => true]));
            self::assertStringContainsString($message, $test->getDisplay());
            self::assertStringNotContainsString('example.test', $test->getDisplay());
            self::assertStringNotContainsString('private diagnostic', $test->getDisplay());
        } finally {
            unlink($file);
        }
    }

    /**
     * Supplies safe messages for expected package outcomes
     *
     * @return iterable<array{string, int, string}>
     */
    public static function outcomes(): iterable
    {
        yield 'committed' => ['success', Command::SUCCESS, 'Pending Super Admin prepared'];
        yield 'refused' => ['conflict', Command::FAILURE, 'bootstrap refused'];
        yield 'uncertain' => ['uncertain', Command::FAILURE, 'may have committed'];
        yield 'rolled back' => ['failed', Command::FAILURE, 'did not commit'];
    }
}
