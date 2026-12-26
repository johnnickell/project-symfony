<?php

declare(strict_types=1);

namespace App\Adapter\Console\Account;

use App\Adapter\Console\LocalCheckoutOrigin;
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
        private readonly ActivationGrantRepository $activationGrantRepository,
        private readonly PasswordResetGrantRepository $passwordResetGrantRepository,
        private readonly CommandBus $commandBus,
        private readonly Clock $clock,
        private readonly ?string $configuredOrigin,
        private readonly ?string $verifiedCheckoutOrigin
    ) {
        parent::__construct();
    }

    /**
     * @inheritDoc
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!LocalCheckoutOrigin::matches($this->configuredOrigin, $this->verifiedCheckoutOrigin)) {
            $output->writeln('Account delivery needs the verified HTTPS origin. Check local account readiness.');

            return Command::FAILURE;
        }

        try {
            $currentTime = $this->clock->now();
            $systemId = SystemId::generate();
            $processedCount = 0;
            foreach ([$this->activationGrantRepository, $this->passwordResetGrantRepository] as $repository) {
                foreach ($repository->findExpired($currentTime, self::LIMIT_PER_KIND) as $deliveryWork) {
                    $deliveryId = $deliveryWork->getDeliveryId();
                    $userId = $deliveryWork->getUserId();
                    $this->commandBus->execute(match (true) {
                        $deliveryId instanceof ActivationDeliveryId    => new ExpireInvitationDelivery(
                            $systemId,
                            $userId,
                            $deliveryId,
                            $currentTime
                        ),
                        $deliveryId instanceof PasswordResetDeliveryId => new ExpirePasswordResetDelivery(
                            $systemId,
                            $userId,
                            $deliveryId,
                            $currentTime
                        ),
                        default => throw new LogicException('Unsupported credential delivery work.')
                    });
                    $processedCount++;
                }

                foreach ($repository->findDue($currentTime, self::LIMIT_PER_KIND) as $deliveryWork) {
                    $deliveryId = $deliveryWork->getDeliveryId();
                    $userId = $deliveryWork->getUserId();
                    $this->commandBus->execute(match (true) {
                        $deliveryId instanceof ActivationDeliveryId    => new DeliverUserInvitation(
                            $systemId,
                            $userId,
                            $deliveryId
                        ),
                        $deliveryId instanceof PasswordResetDeliveryId => new DeliverPasswordReset(
                            $systemId,
                            $userId,
                            $deliveryId
                        ),
                        default => throw new LogicException('Unsupported credential delivery work.')
                    });
                    $processedCount++;
                }
            }
        } catch (Throwable) {
            $output->writeln('Account delivery batch interrupted. Check persisted status before another batch.');

            return Command::FAILURE;
        }

        $output->writeln(sprintf(
            'Dispatched %d account delivery operations. Check persisted status for outcomes.',
            $processedCount
        ));

        return Command::SUCCESS;
    }
}
