<?php

declare(strict_types=1);

namespace App\Adapter\Console\Account;

use App\Adapter\Persistence\Access\DbalBootstrapEvidence;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationDeliveryId;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Command\ResendInvitationDelivery;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Command\RetryInvitationDelivery;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Query\FindInvitationDeliveryStatus;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Query\InvitationDeliveryStatusView;
use Fight\AccessControl\Domain\AccessControl\Audit\SystemId;
use Fight\AccessControl\Domain\AccessControl\User\Query\GetUserById;
use Fight\AccessControl\Domain\AccessControl\User\Query\UserView;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\AccessControl\Domain\AccessControl\User\UserState;
use Fight\Common\Application\Error\Exception\ResourceNotFound;
use Fight\Common\Application\Error\Exception\StateConflict;
use Fight\Common\Application\Messaging\Command\SynchronousCommandBus;
use Fight\Common\Application\Messaging\Query\QueryBus;
use Fight\Common\Domain\Exception\DomainException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Class BootstrapInvitationCommand
 *
 * Inspects one retained bootstrap attempt and admits recovery only for its exact current generation.
 */
#[AsCommand(self::NAME, 'Inspect or recover the invitation for the retained bootstrap User ID')]
final class BootstrapInvitationCommand extends Command
{
    public const string NAME = 'access:bootstrap:invitation';

    /**
     * Constructs BootstrapInvitationCommand
     */
    public function __construct(
        private readonly QueryBus $queries,
        private readonly SynchronousCommandBus $commands,
        private readonly DbalBootstrapEvidence $evidence,
        private readonly SystemId $systemId,
        private readonly string $environment,
        private readonly ?string $origin,
        private readonly ?string $verifiedOrigin
    ) {
        parent::__construct();
    }

    /**
     * @inheritDoc
     */
    protected function configure(): void
    {
        $this->addArgument('user-id', InputArgument::REQUIRED, 'Retained bootstrap User ID')
            ->addOption('retry', null, InputOption::VALUE_REQUIRED, 'Retry this exact activation delivery ID')
            ->addOption('resend', null, InputOption::VALUE_REQUIRED, 'Replace this exact activation delivery ID')
            ->addOption('confirm', null, InputOption::VALUE_NONE, 'Confirm the selected recovery operation');
    }

    /**
     * @inheritDoc
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if ($this->environment !== 'local' || !LocalAccountOrigin::matches($this->origin, $this->verifiedOrigin)) {
            $output->writeln('Bootstrap invitation inspection requires a verified local account environment.');

            return Command::FAILURE;
        }

        if ($output->isSilent()) {
            return Command::INVALID;
        }

        $retry = $input->getOption('retry');
        $resend = $input->getOption('resend');
        $expected = $retry ?? $resend;
        if (($retry !== null && $resend !== null) || ($expected !== null && !$input->getOption('confirm'))) {
            $output->writeln('Supply one exact delivery ID for retry or resend and use --confirm.');

            return Command::INVALID;
        }

        try {
            $userId = UserId::fromString((string) $input->getArgument('user-id'));
            $deliveryId = $expected === null ? null : ActivationDeliveryId::fromString((string) $expected);
        } catch (DomainException) {
            $output->writeln('Supply valid User and activation delivery IDs.');

            return Command::INVALID;
        }

        try {
            $original = $this->evidence->originalDelivery($userId);
            if ($original === null) {
                $output->writeln('No committed bootstrap record was verified. Escalate before retrying.');

                return Command::FAILURE;
            }

            $output->writeln([
                'Bootstrap commit confirmed for User ID: '.$userId->toString(),
                'Original activation delivery ID: '.$original->toString()
            ]);
            $user = $this->queries->fetch(new GetUserById($userId));
            $invitation = $this->queries->fetch(new FindInvitationDeliveryStatus($userId));
            if (
                !$user instanceof UserView || !$invitation instanceof InvitationDeliveryStatusView
                || !$invitation->isBootstrap()
            ) {
                $output->writeln('No current bootstrap invitation was verified.');

                return $deliveryId === null ? Command::SUCCESS : Command::FAILURE;
            }

            if ($deliveryId === null) {
                $output->writeln([
                    'Current User state: '.$user->getState()->value,
                    'Current activation delivery ID: '.$invitation->getActivationDeliveryId()->toString(),
                    'Current delivery status: '.$invitation->getStatus()->value,
                    'Current expiry: '.$invitation->getExpiresAt()->format(DATE_ATOM)
                ]);

                return Command::SUCCESS;
            }

            if (
                $user->getState() !== UserState::PENDING_ACTIVATION
                || !$invitation->getActivationDeliveryId()->equals($deliveryId)
            ) {
                throw new StateConflict();
            }

            $this->commands->execute($retry !== null ? new RetryInvitationDelivery(
                $this->systemId,
                $userId,
                $deliveryId
            ) : new ResendInvitationDelivery($this->systemId, $userId, $deliveryId));
        } catch (ResourceNotFound) {
            $output->writeln('No current bootstrap User was found.');

            return $deliveryId === null ? Command::SUCCESS : Command::FAILURE;
        } catch (StateConflict) {
            $output->writeln('Bootstrap invitation recovery refused. Inspect the current generation.');

            return Command::FAILURE;
        } catch (Throwable) {
            $output->writeln('Bootstrap invitation operation interrupted. Inspect this same attempt before retrying.');

            return Command::FAILURE;
        }

        $output->writeln('Bootstrap invitation recovery recorded. Inspect the current generation for delivery status.');

        return Command::SUCCESS;
    }
}
