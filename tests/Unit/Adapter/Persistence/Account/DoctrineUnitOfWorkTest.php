<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Persistence\Account;

use App\Adapter\Persistence\Account\DoctrineUnitOfWork;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Fight\Common\Adapter\Persistence\Doctrine\Exception\DbalTransactionOutcomeUncertain;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Class DoctrineUnitOfWorkTest
 */
#[CoversClass(DoctrineUnitOfWork::class)]
final class DoctrineUnitOfWorkTest extends TestCase
{
    /**
     * Flushes pending changes before committing on the same connection
     */
    public function testFlushPrecedesCommit(): void
    {
        $steps = [];
        $connection = $this->createMock(Connection::class);
        $connection->method('isAutoCommit')->willReturn(true);
        $connection->expects($this->once())->method('beginTransaction')->willReturnCallback(
            static function () use (&$steps): void {
                $steps[] = 'begin';
            }
        );
        $connection->expects($this->once())->method('commit')->willReturnCallback(
            static function () use (&$steps): void {
                self::assertSame(['begin', 'operation', 'flush'], $steps);
            }
        );
        $manager = $this->createMock(EntityManagerInterface::class);
        $manager->method('isOpen')->willReturn(true);
        $manager->method('getConnection')->willReturn($connection);
        $manager->expects($this->once())->method('clear');
        $manager->expects($this->once())->method('flush')->willReturnCallback(
            static function () use (&$steps): void {
                $steps[] = 'flush';
            }
        );
        $work = new DoctrineUnitOfWork($manager);

        self::assertSame('saved', $work->commitTransactional(static function () use (&$steps): string {
            $steps[] = 'operation';

            return 'saved';
        }));
    }

    /**
     * Rolls back and clears pending changes when a flush fails before commit
     */
    public function testFailedFlushDoesNotCommit(): void
    {
        $failure = new RuntimeException('flush failed');
        $connection = $this->createMock(Connection::class);
        $connection->method('isAutoCommit')->willReturn(true);
        $connection->expects($this->never())->method('commit');
        $connection->expects($this->once())->method('rollBack');
        $manager = $this->createMock(EntityManagerInterface::class);
        $manager->method('isOpen')->willReturn(true);
        $manager->method('getConnection')->willReturn($connection);
        $manager->expects($this->once())->method('flush')->willThrowException($failure);
        $manager->expects($this->once())->method('clear');
        $this->expectExceptionObject($failure);
        new DoctrineUnitOfWork($manager)->commitTransactional(static fn(): string => 'not committed');
    }

    /**
     * Reports an unknown commit result and does not allow the operation to be replayed
     */
    public function testLostCommitAcknowledgementClosesTheWorkBoundary(): void
    {
        $lost = new RuntimeException('commit acknowledgement unavailable');
        $connection = $this->createMock(Connection::class);
        $connection->method('isAutoCommit')->willReturn(true);
        $connection->expects($this->once())->method('commit')->willThrowException($lost);
        $manager = $this->createMock(EntityManagerInterface::class);
        $manager->method('isOpen')->willReturn(true);
        $manager->method('getConnection')->willReturn($connection);
        $manager->expects($this->once())->method('flush');
        $manager->expects($this->once())->method('clear');
        $work = new DoctrineUnitOfWork($manager);

        try {
            $work->commitTransactional(static fn(): string => 'unknown');
            self::fail('The lost acknowledgement was treated as success.');
        } catch (DbalTransactionOutcomeUncertain $dbalTransactionOutcomeUncertain) {
            self::assertSame($lost, $dbalTransactionOutcomeUncertain->getPrevious());
        }

        self::assertTrue($work->isClosed());
        $this->expectException(LogicException::class);
        $work->commitTransactional(static fn() => self::fail('An uncertain write was replayed.'));
    }
}
