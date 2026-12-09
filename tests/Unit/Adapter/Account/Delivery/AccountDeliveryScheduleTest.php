<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Account\Delivery;

use App\Adapter\Account\Delivery\AccountDeliverySchedule;
use App\Adapter\Account\Delivery\ScanPendingAccountEmail;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Process\Process;
use Symfony\Component\Scheduler\Event\PreRunEvent;
use Symfony\Component\Scheduler\Generator\MessageContext;
use Symfony\Component\Scheduler\Generator\MessageGenerator;
use Symfony\Component\Scheduler\Trigger\TriggerInterface;

/**
 * Tests cadence, overdue ticks and safe progress for the local account scan
 */
#[CoversClass(AccountDeliverySchedule::class)]
final class AccountDeliveryScheduleTest extends TestCase
{
    /**
     * Starts from now, then coalesces late ticks instead of replaying them
     */
    public function testDoesNotReplayTicks(): void
    {
        $clock = new MockClock('2026-12-08T12:00:30Z');
        $lock = $this->createStub(LockInterface::class);
        $lock->method('acquire')->willReturn(true);
        $schedule = new AccountDeliverySchedule($lock, $clock, $this->createStub(Process::class), new NullLogger());
        $worker = new MessageGenerator($schedule, 'account_delivery', $clock);

        self::assertSame([], iterator_to_array($worker->getMessages()));
        $clock->modify('+29 seconds');
        self::assertSame([], iterator_to_array($worker->getMessages()));
        $clock->modify('+1 second');
        $messages = $worker->getMessages();
        self::assertInstanceOf(ScanPendingAccountEmail::class, $messages->current());
        self::assertSame('12:01:00', $messages->key()->triggeredAt->format('H:i:s'));
        $messages->next();
        self::assertFalse($messages->valid());
        $clock->modify('+3 minutes');
        $messages = $worker->getMessages();
        self::assertInstanceOf(ScanPendingAccountEmail::class, $messages->current());
        self::assertSame('12:04:00', $messages->key()->triggeredAt->format('H:i:s'));
        $messages->next();
        self::assertFalse($messages->valid());
    }

    /**
     * Cancels only ticks that this scan has already overtaken
     */
    public function testSkipsOnlyAccountTicksThroughThePreviousFinish(): void
    {
        $clock = new MockClock('2026-12-08T12:00:00Z');
        $batch = $this->createMock(Process::class);
        $batch->expects($this->once())->method('run')->willReturnCallback(static function () use ($clock): int {
            $clock->modify('+75 seconds');

            return 0;
        });
        $schedule = new AccountDeliverySchedule(
            $this->createStub(LockInterface::class),
            $clock,
            $batch,
            new NullLogger()
        );
        $message = new ScanPendingAccountEmail();
        $tick = fn (string $name, string $at): PreRunEvent => new PreRunEvent(
            $schedule,
            new MessageContext(
                $name,
                'tick',
                $this->createStub(TriggerInterface::class),
                new DateTimeImmutable($at)
            ),
            $message
        );
        $first = $tick('account_delivery', '2026-12-08T12:00:00Z');
        $schedule->skipOverrun($first);
        self::assertFalse($first->shouldCancel());
        $schedule->scan($message);

        $overrun = $tick('account_delivery', '2026-12-08T12:01:00Z');
        $next = $tick('account_delivery', '2026-12-08T12:02:00Z');
        $unrelated = $tick('another_schedule', '2026-12-08T12:01:00Z');
        $schedule->skipOverrun($overrun);
        $schedule->skipOverrun($next);
        $schedule->skipOverrun($unrelated);
        self::assertTrue($overrun->shouldCancel());
        self::assertFalse($next->shouldCancel());
        self::assertFalse($unrelated->shouldCancel());
    }

    /**
     * Reports both CLI failure and a broken process without leaking diagnostics
     */
    #[DataProvider('failedBatches')]
    public function testReportsFailedScanSafely(?RuntimeException $failure): void
    {
        $batch = $this->createMock(Process::class);
        $run = $batch->expects($this->once())->method('run');
        if ($failure === null) {
            $run->willReturn(1);
        } else {
            $run->willThrowException($failure);
        }

        $log = $this->createMock(LoggerInterface::class);
        $log->expects($this->once())->method('info')->with('Account delivery scan started.');
        $log->expects($this->once())->method('error')->with(
            'Account delivery scan failed. Check local readiness and persisted delivery status.'
        );
        $schedule = new AccountDeliverySchedule($this->createStub(LockInterface::class), new MockClock(), $batch, $log);

        $schedule->scan(new ScanPendingAccountEmail());
    }

    /**
     * Supplies an unsuccessful exit and an execution fault
     *
     * @return iterable<array{?RuntimeException}>
     */
    public static function failedBatches(): iterable
    {
        yield 'nonzero exit' => [null];
        yield 'process exception' => [new RuntimeException('private diagnostic')];
    }
}
