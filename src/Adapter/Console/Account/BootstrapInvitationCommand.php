<?php

declare(strict_types=1);

namespace App\Adapter\Console\Account;

use App\Adapter\Console\LocalCheckoutOrigin;
use App\Adapter\Persistence\Repository\Access\DbalBootstrapEvidenceRepository;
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
        private readonly QueryBus $queryBus,
        private readonly SynchronousCommandBus $synchronousCommandBus,
        private readonly DbalBootstrapEvidenceRepository $bootstrapEvidenceRepository,
        private readonly SystemId $systemId,
        private readonly string $kernelEnvironment,
        private readonly ?string $configuredOrigin,
        private readonly ?string $verifiedCheckoutOrigin
    ) {
        parent::__construct();
    }

    /**
     * @inheritDoc
     */
    protected function configure(): void
    {
        $this->addArgument('user-id', InputArgument::REQUIRED, 'Retained bootstrap User ID')
            ->addArgument('operation', InputArgument::OPTIONAL, 'retry or resend')
            ->addArgument('delivery-id', InputArgument::OPTIONAL, 'Exact current activation delivery ID')
            ->addOption('confirm', null, InputOption::VALUE_NONE, 'Confirm the selected recovery operation')
            ->setHelp(<<<'HELP'
                Inspect: %command.name% USER_ID
                Recover: %command.name% USER_ID retry|resend DELIVERY_ID --confirm
                HELP);
    }

    /**
     * @inheritDoc
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if ($output->isSilent()) {
            return Command::INVALID;
        }

        if (
            $this->kernelEnvironment !== 'local'
            || !LocalCheckoutOrigin::matches($this->configuredOrigin, $this->verifiedCheckoutOrigin)
        ) {
            $output->writeln(
                'Bootstrap invitation inspection requires a verified local account environment.',
                OutputInterface::VERBOSITY_QUIET
            );

            return Command::FAILURE;
        }

        $operation = $input->getArgument('operation');
        $requestedDeliveryId = $input->getArgument('delivery-id');
        $confirmed = $input->getOption('confirm');
        $inspect = $operation === null && $requestedDeliveryId === null && !$confirmed;
        if (
            !$inspect
            && (!in_array($operation, ['retry', 'resend'], true) || $requestedDeliveryId === null || !$confirmed)
        ) {
            $output->writeln(
                'Inspect with USER_ID alone or recover with USER_ID retry|resend DELIVERY_ID --confirm.',
                OutputInterface::VERBOSITY_QUIET
            );

            return Command::INVALID;
        }

        try {
            $userId = UserId::fromString((string) $input->getArgument('user-id'));
            $activationDeliveryId = null;
            if ($requestedDeliveryId !== null) {
                $activationDeliveryId = ActivationDeliveryId::fromString((string) $requestedDeliveryId);
            }
        } catch (DomainException) {
            $output->writeln('Supply valid User and activation delivery IDs.', OutputInterface::VERBOSITY_QUIET);

            return Command::INVALID;
        }

        $inspectionExit = Command::FAILURE;
        try {
            $originalActivationDeliveryId = $this->bootstrapEvidenceRepository->findOriginalActivationDeliveryId(
                $userId
            );
            if ($originalActivationDeliveryId === null) {
                $output->writeln(
                    'Warning: No bootstrap receipt was found. The original commit is unverified; recovery is blocked.',
                    OutputInterface::VERBOSITY_QUIET
                );
                if (!$inspect) {
                    return Command::FAILURE;
                }
            } else {
                $inspectionExit = Command::SUCCESS;
                $output->writeln([
                    'Bootstrap commit confirmed for User ID: '.$userId->toString(),
                    'Original activation delivery ID: '.$originalActivationDeliveryId->toString()
                ], OutputInterface::VERBOSITY_QUIET);
            }

            $userView = $this->queryBus->fetch(new GetUserById($userId));
            if ($inspect && $userView instanceof UserView) {
                $output->writeln('Current User state: '.$userView->getState()->value, OutputInterface::VERBOSITY_QUIET);
            }

            $invitationDeliveryStatus = $this->queryBus->fetch(new FindInvitationDeliveryStatus($userId));
            if (
                !$userView instanceof UserView || !$invitationDeliveryStatus instanceof InvitationDeliveryStatusView
                || !$invitationDeliveryStatus->isBootstrap()
            ) {
                $output->writeln('No current bootstrap invitation was verified.', OutputInterface::VERBOSITY_QUIET);

                return $inspect ? $inspectionExit : Command::FAILURE;
            }

            if ($activationDeliveryId === null) {
                $output->writeln([
                    'Current activation delivery ID: '.$invitationDeliveryStatus->getActivationDeliveryId()->toString(),
                    'Current delivery status: '.$invitationDeliveryStatus->getStatus()->value,
                    'Current expiry: '.$invitationDeliveryStatus->getExpiresAt()->format(DATE_ATOM)
                ], OutputInterface::VERBOSITY_QUIET);

                return $inspectionExit;
            }

            if (
                $userView->getState() !== UserState::PENDING_ACTIVATION
                || !$invitationDeliveryStatus->getActivationDeliveryId()->equals($activationDeliveryId)
            ) {
                throw new StateConflict();
            }

            $this->synchronousCommandBus->execute($operation === 'retry' ? new RetryInvitationDelivery(
                $this->systemId,
                $userId,
                $activationDeliveryId
            ) : new ResendInvitationDelivery($this->systemId, $userId, $activationDeliveryId));
        } catch (ResourceNotFound) {
            $output->writeln('No current bootstrap User was found.', OutputInterface::VERBOSITY_QUIET);

            return $inspect ? $inspectionExit : Command::FAILURE;
        } catch (StateConflict) {
            $output->writeln(
                'Bootstrap invitation recovery refused. Inspect the current generation.',
                OutputInterface::VERBOSITY_QUIET
            );

            return Command::FAILURE;
        } catch (Throwable) {
            $output->writeln(
                'Bootstrap invitation operation interrupted. Inspect this same attempt before retrying.',
                OutputInterface::VERBOSITY_QUIET
            );

            return Command::FAILURE;
        }

        $output->writeln(
            'Bootstrap invitation recovery recorded. Inspect the current generation for delivery status.',
            OutputInterface::VERBOSITY_QUIET
        );

        return Command::SUCCESS;
    }
}
