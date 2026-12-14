<?php

declare(strict_types=1);

namespace App\Tests\Integration\Adapter\Persistence\Account;

use App\Adapter\Persistence\Account\AccountDatabasePassword;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * Tests the default Doctrine password reader against a real local file
 */
#[CoversNothing]
final class AccountDatabasePasswordFileTest extends TestCase
{
    /**
     * Supplies the current bytes from a real password file to the driver
     */
    public function testReadsTheCurrentPasswordFile(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'account-password-');
        self::assertIsString($file);
        try {
            $driver = $this->createMock(Driver::class);
            $driver->expects($this->once())->method('connect')->with(['password' => 'synthetic-password'])
                ->willReturn($this->createStub(Connection::class));

            $wrapped = new AccountDatabasePassword($file)->wrap($driver);
            self::assertSame(18, file_put_contents($file, 'synthetic-password'));
            $wrapped->connect([]);
        } finally {
            unlink($file);
        }
    }
}
