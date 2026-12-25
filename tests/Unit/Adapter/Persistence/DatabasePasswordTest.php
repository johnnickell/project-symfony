<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Persistence;

use App\Adapter\Persistence\DatabasePassword;
use App\Tests\Fixture\Account\PasswordMemoryStream;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Tests the database secret at the driver connection boundary
 */
#[CoversClass(DatabasePassword::class)]
final class DatabasePasswordTest extends TestCase
{
    /**
     * Reads the configured file only once the driver is asked to connect
     */
    public function testLoadsThePasswordWhenConnecting(): void
    {
        $reads = [];
        $read = static function (string $file, int $length) use (&$reads): string {
            $reads[] = [$file, $length];

            return " synthetic-password\n";
        };
        $connection = $this->createStub(Connection::class);
        $driver = $this->createMock(Driver::class);
        $driver->expects($this->once())->method('connect')->with([
            'user' => 'fixture', 'password' => 'synthetic-password'
        ])->willReturn($connection);

        $wrapped = new DatabasePassword('/fixture/password', $read)->wrap($driver);
        self::assertSame([], $reads);
        self::assertSame($connection, $wrapped->connect(['user' => 'fixture']));
        self::assertSame([['/fixture/password', 4097]], $reads);
    }

    /**
     * Never opens a database connection when the password file is unusable
     */
    #[TestWith([false])]
    #[TestWith([''])]
    #[TestWith([" \n"])]
    #[TestWith(['oversize'])]
    public function testRejectsUnreadableBlankOrOversizedPasswords(string|false $contents): void
    {
        $value = $contents === 'oversize' ? str_repeat('x', 4097) : $contents;
        $read = static fn (string $file, int $length): string|false => $value;
        $driver = $this->createMock(Driver::class);
        $driver->expects($this->never())->method('connect');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('Application database requires a readable private password file.');
        new DatabasePassword('/fixture/password', $read)->wrap($driver)->connect(['user' => 'fixture']);
    }

    /**
     * Accepts the maximum valid length from a regular stream with the default reader
     */
    public function testDefaultReaderAcceptsARegularFile(): void
    {
        $connection = $this->createStub(Connection::class);
        $driver = $this->createMock(Driver::class);
        $driver->expects($this->once())->method('connect')->with(['password' => str_repeat('x', 4096)])
            ->willReturn($connection);

        self::assertTrue(stream_wrapper_register('accountpassfixture', PasswordMemoryStream::class));
        try {
            $wrapped = new DatabasePassword('accountpassfixture://memory/regular')->wrap($driver);
            self::assertSame($connection, $wrapped->connect([]));
        } finally {
            stream_wrapper_unregister('accountpassfixture');
        }
    }

    /**
     * Rejects a non-regular path even if its stream could yield bytes
     */
    public function testDefaultReaderRejectsANonRegularFile(): void
    {
        $driver = $this->createMock(Driver::class);
        $driver->expects($this->never())->method('connect');

        self::assertTrue(stream_wrapper_register('accountpassfixture', PasswordMemoryStream::class));
        try {
            $this->expectException(RuntimeException::class);
            new DatabasePassword('accountpassfixture://memory/directory')->wrap($driver)->connect([]);
        } finally {
            stream_wrapper_unregister('accountpassfixture');
        }
    }
}
