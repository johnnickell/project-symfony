<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Persistence\Account;

use App\Adapter\Persistence\Account\AccountDatabasePassword;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Tests the database secret at the driver connection boundary
 */
#[CoversClass(AccountDatabasePassword::class)]
final class AccountDatabasePasswordTest extends TestCase
{
    /**
     * Reads the configured file only once the driver is asked to connect
     */
    public function testLoadsThePasswordWhenConnecting(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'account-password-');
        self::assertIsString($file);
        $connection = $this->createStub(Connection::class);
        $driver = $this->createMock(Driver::class);
        $driver->expects($this->once())->method('connect')->with([
            'user' => 'fixture', 'password' => 'synthetic-password'
        ])->willReturn($connection);

        try {
            $wrapped = new AccountDatabasePassword($file)->wrap($driver);
            file_put_contents($file, "synthetic-password\n");
            self::assertSame($connection, $wrapped->connect(['user' => 'fixture']));
        } finally {
            unlink($file);
        }
    }

    /**
     * Never opens a database connection when the password file is unusable
     */
    #[TestWith([null])]
    #[TestWith([" \n"])]
    #[TestWith(['oversize'])]
    public function testRejectsMissingBlankOrOversizedPasswords(?string $contents): void
    {
        $file = tempnam(sys_get_temp_dir(), 'account-password-');
        self::assertIsString($file);
        $driver = $this->createMock(Driver::class);
        $driver->expects($this->never())->method('connect');

        try {
            if ($contents === null) {
                unlink($file);
            } else {
                file_put_contents($file, $contents === 'oversize' ? str_repeat('x', 4097) : $contents);
            }

            $this->expectException(RuntimeException::class);
            new AccountDatabasePassword($file)->wrap($driver)->connect(['user' => 'fixture']);
        } finally {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }
}
