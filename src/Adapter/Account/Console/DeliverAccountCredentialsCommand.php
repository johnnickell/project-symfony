<?php

declare(strict_types=1);

namespace App\Adapter\Account\Console;

use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationDeliveryId;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationGrantRepository;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Command\DeliverUserInvitation;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Command\ExpireInvitationDelivery;
use Fight\AccessControl\Domain\AccessControl\Audit\SystemId;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\Command\DeliverPasswordReset;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\Command\ExpirePasswordResetDelivery;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\PasswordResetDeliveryId;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\PasswordResetGrantRepository;
use Fight\Common\Application\Messaging\Command\CommandBus;
use LogicException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Class DeliverAccountCredentialsCommand
 *
 * Processes a bounded batch of local invitation and password reset work
 */
#[AsCommand('app:account:deliver', 'Process one batch of local invitations and password resets')]
final class DeliverAccountCredentialsCommand extends Command
{
    private const int LIMIT_PER_KIND = 25;

    /**
     * Constructs DeliverAccountCredentialsCommand
     */
    public function __construct(
        private readonly ActivationGrantRepository $invitations,
        private readonly PasswordResetGrantRepository $resets,
        private readonly CommandBus $commands,
        private readonly Clock $clock,
        private readonly ?string $origin,
        private readonly ?string $verifiedOrigin
    ) {
        parent::__construct();
    }

    /**
     * @inheritDoc
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $format = '~\Ahttps://[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.localhost:([1-9][0-9]{3,4})\z~';
        if (
            $this->origin === null || $this->origin !== $this->verifiedOrigin
            || preg_match($format, $this->origin, $parts) !== 1
            || (int) $parts[1] < 1024 || (int) $parts[1] > 65535
        ) {
            $output->writeln('Account delivery needs the verified HTTPS origin. Check local account readiness.');

            return Command::FAILURE;
        }

        try {
            $at = $this->clock->now();
            $actor = SystemId::generate();
            $processed = 0;
            foreach ([$this->invitations, $this->resets] as $repository) {
                foreach ($repository->findExpired($at, self::LIMIT_PER_KIND) as $work) {
                    $id = $work->getDeliveryId();
                    $user = $work->getUserId();
                    $this->commands->execute(match (true) {
                        $id instanceof ActivationDeliveryId    => new ExpireInvitationDelivery($actor, $user, $id, $at),
                        $id instanceof PasswordResetDeliveryId => new ExpirePasswordResetDelivery(
                            $actor,
                            $user,
                            $id,
                            $at
                        ),
                        default => throw new LogicException('Unsupported credential delivery work.')
                    });
                    $processed++;
                }

                foreach ($repository->findDue($at, self::LIMIT_PER_KIND) as $work) {
                    $id = $work->getDeliveryId();
                    $user = $work->getUserId();
                    $this->commands->execute(match (true) {
                        $id instanceof ActivationDeliveryId    => new DeliverUserInvitation($actor, $user, $id),
                        $id instanceof PasswordResetDeliveryId => new DeliverPasswordReset($actor, $user, $id),
                        default => throw new LogicException('Unsupported credential delivery work.')
                    });
                    $processed++;
                }
            }
        } catch (Throwable) {
            $output->writeln('Account delivery batch interrupted. Check persisted status before another batch.');

            return Command::FAILURE;
        }

        $output->writeln(sprintf(
            'Dispatched %d account delivery operations. Check persisted status for outcomes.',
            $processed
        ));

        return Command::SUCCESS;
    }
}
