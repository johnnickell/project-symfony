<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Account\Persistence;

use App\Adapter\Account\Persistence\DbalAccountAuthAttempts;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\Common\Application\Error\Exception\ServiceUnavailable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tests fail-closed admission on broken or non-independent storage
 */
#[CoversClass(DbalAccountAuthAttempts::class)]
final class DbalAccountAuthAttemptsTest extends TestCase
{
    /**
     * Refuses to lend authority from a corrupted persisted window
     */
    #[DataProvider('badStorage')]
    public function testUnavailableWhenStorageIsMalformed(string|false $stored): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('transactional')->willReturnCallback(static fn (callable $work): mixed => $work($db));
        $db->method('fetchOne')->willReturn($stored);
        $db->expects($this->never())->method('update');
        $clock = $this->createStub(Clock::class);
        $clock->method('now')->willReturn(new DateTimeImmutable('@1800000000'));
        $this->expectException(ServiceUnavailable::class);

        new DbalAccountAuthAttempts($db, $clock)->consume([str_repeat('a', 64) => 5]);
    }

    /**
     * Supplies missing history and an invalid stored timestamp
     *
     * @return iterable<array{string|false}>
     */
    public static function badStorage(): iterable
    {
        yield [false];
        yield ['["bad"]'];
    }

    /**
     * Refuses to claim independent commit in an existing transaction
     */
    public function testRefusesToShareAccountTransaction(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('isTransactionActive')->willReturn(true);
        $db->expects($this->never())->method('executeStatement');
        $this->expectException(ServiceUnavailable::class);

        new DbalAccountAuthAttempts($db, $this->createStub(Clock::class))->consume([str_repeat('a', 64) => 5]);
    }
}
