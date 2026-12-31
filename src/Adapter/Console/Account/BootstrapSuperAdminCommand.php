<?php

declare(strict_types=1);

namespace App\Adapter\Console\Account;

use App\Adapter\Console\LocalCheckoutOrigin;
use Fight\AccessControl\Domain\AccessControl\Audit\SystemId;
use Fight\AccessControl\Domain\AccessControl\Bootstrap\Command\BootstrapSuperAdmin;
use Fight\AccessControl\Domain\AccessControl\Bootstrap\Exception\BootstrapCommitUncertainException;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Adapter\Persistence\Doctrine\Exception\DbalTransactionOutcomeUncertain;
use Fight\Common\Application\Error\Exception\StateConflict;
use Fight\Common\Application\Messaging\Command\SynchronousCommandBus;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Class BootstrapSuperAdminCommand
 *
 * Admits a confirmed local operator and retains the attempt identity before synchronous dispatch.
 */
#[AsCommand(self::NAME, 'Prepare the first pending Super Admin for this local installation')]
final class BootstrapSuperAdminCommand extends Command
{
    public const string NAME = 'access:bootstrap:admin';

    /**
     * Constructs BootstrapSuperAdminCommand
     */
    public function __construct(
        private readonly SynchronousCommandBus $synchronousCommandBus,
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
        $this->addArgument('email', InputArgument::REQUIRED, 'Email address for the first Super Admin')
            ->addOption('confirm', null, InputOption::VALUE_NONE, 'Confirm first Super Admin setup');
    }

    /**
     * @inheritDoc
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if ($output->isSilent()) {
            return Command::INVALID;
        }

        if (!$input->getOption('confirm')) {
            $output->writeln('Super Admin bootstrap requires --confirm.', OutputInterface::VERBOSITY_QUIET);

            return Command::INVALID;
        }

        if (
            $this->kernelEnvironment !== 'local'
            || !LocalCheckoutOrigin::matches($this->configuredOrigin, $this->verifiedCheckoutOrigin)
        ) {
            $output->writeln(
                'Super Admin bootstrap requires a verified local account environment.',
                OutputInterface::VERBOSITY_QUIET
            );

            return Command::FAILURE;
        }

        $address = $input->getArgument('email');
        $emailAddress = null;
        if (is_string($address) && strlen($address) <= 254) {
            try {
                $emailAddress = EmailAddress::fromString(EmailAddress::fromString($address)->canonical());
            } catch (Throwable) {
                $emailAddress = null;
            }
        }

        if ($emailAddress === null) {
            $output->writeln(
                'Enter a valid email address for the first Super Admin.',
                OutputInterface::VERBOSITY_QUIET
            );

            return Command::INVALID;
        }

        $userId = UserId::generate();
        $output->writeln('Bootstrap User ID: '.$userId->toString(), OutputInterface::VERBOSITY_QUIET);
        try {
            $this->synchronousCommandBus->execute(new BootstrapSuperAdmin($this->systemId, $userId, $emailAddress));
        } catch (StateConflict) {
            $output->writeln(
                'Super Admin bootstrap refused. Check fresh installation eligibility or inspect the original User ID.',
                OutputInterface::VERBOSITY_QUIET
            );

            return Command::FAILURE;
        } catch (BootstrapCommitUncertainException | DbalTransactionOutcomeUncertain) {
            $output->writeln(
                'Bootstrap may have committed. Inspect this attempt before retrying.',
                OutputInterface::VERBOSITY_QUIET
            );

            return Command::FAILURE;
        } catch (Throwable) {
            $output->writeln(
                'Bootstrap did not commit. Check the cause before running it again.',
                OutputInterface::VERBOSITY_QUIET
            );

            return Command::FAILURE;
        }

        $output->writeln(
            'Pending Super Admin prepared. Delivery is handled separately.',
            OutputInterface::VERBOSITY_QUIET
        );

        return Command::SUCCESS;
    }
}
