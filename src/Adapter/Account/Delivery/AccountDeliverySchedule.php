<?php

declare(strict_types=1);

namespace App\Adapter\Account\Delivery;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Process\Process;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\Event\PreRunEvent;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;
use Throwable;

/**
 * Class AccountDeliverySchedule
 *
 * Schedules the same bounded recovery command used by local operators
 */
#[AsSchedule('account_delivery')]
final class AccountDeliverySchedule implements ScheduleProviderInterface
{
    private ?DateTimeImmutable $finishedAt = null;

    /**
     * Constructs AccountDeliverySchedule
     */
    public function __construct(
        private readonly LockInterface $lock,
        private readonly ClockInterface $clock,
        private readonly Process $batch,
        private readonly LoggerInterface $log
    ) {
    }

    /**
     * @inheritDoc
     */
    public function getSchedule(): Schedule
    {
        // No persisted schedule checkpoint: the account records are the only work to recover on restart.
        return new Schedule()
            ->with(RecurringMessage::cron('* * * * *', new ScanPendingAccountEmail(), 'UTC'))
            ->lock($this->lock)
            ->processOnlyLastMissedRun(true);
    }

    /**
     * Rejects ticks that fell during the previous scan
     */
    #[AsEventListener]
    public function skipOverrun(PreRunEvent $event): void
    {
        $tick = $event->getMessageContext();
        if (
            $tick->name === 'account_delivery'
            && $this->finishedAt !== null && $tick->triggeredAt <= $this->finishedAt
        ) {
            $event->shouldCancel(true);
        }
    }

    /**
     * Runs one fresh local CLI batch and reports only safe scheduler progress
     */
    #[AsMessageHandler(fromTransport: 'scheduler_account_delivery')]
    public function scan(ScanPendingAccountEmail $message): void
    {
        $this->log->info('Account delivery scan started.');
        try {
            $success = $this->batch->run() === 0;
        } catch (Throwable) {
            $success = false;
        }

        $this->finishedAt = $this->clock->now();
        if (!$success) {
            $this->log->error('Account delivery scan failed. Check local readiness and persisted delivery status.');

            return;
        }

        $this->log->info('Account delivery scan completed. Check persisted status for provider outcomes.');
    }
}
