<?php

declare(strict_types=1);

namespace App\Adapter\Console\Account;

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
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Class BootstrapSuperAdminCommand
 *
 * Admits a confirmed local operator and retains the attempt identity before synchronous dispatch.
 */
#[AsCommand('access:bootstrap:admin', 'Prepare the first pending Super Admin for this local installation')]
final class BootstrapSuperAdminCommand extends Command
{
    /**
     * Constructs BootstrapSuperAdminCommand
     */
    public function __construct(
        private readonly SynchronousCommandBus $commands,
        private readonly SystemId $systemId,
        private readonly string $emailFile,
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
        $this->addOption('confirm', null, InputOption::VALUE_NONE, 'Confirm the configured first Super Admin');
    }

    /**
     * @inheritDoc
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!$input->getOption('confirm')) {
            $output->writeln('Super Admin bootstrap requires --confirm.');

            return Command::INVALID;
        }

        if ($this->environment !== 'local' || !LocalAccountOrigin::matches($this->origin, $this->verifiedOrigin)) {
            $output->writeln('Super Admin bootstrap requires a verified local account environment.');

            return Command::FAILURE;
        }

        try {
            $address = @file_get_contents($this->emailFile, length: 256);
            if ($address === false || strlen($address) === 256) {
                $output->writeln('The configured bootstrap address is unavailable.');

                return Command::FAILURE;
            }

            $email = EmailAddress::fromString(EmailAddress::fromString(trim($address))->canonical());
        } catch (Throwable) {
            $output->writeln('The configured bootstrap address is invalid.');

            return Command::FAILURE;
        }

        $userId = UserId::generate();
        $output->writeln('Bootstrap User ID: '.$userId->toString(), OutputInterface::VERBOSITY_QUIET);
        try {
            $this->commands->execute(new BootstrapSuperAdmin($this->systemId, $userId, $email));
        } catch (StateConflict) {
            $output->writeln('Super Admin bootstrap refused. Check installation eligibility and the managed catalog.');

            return Command::FAILURE;
        } catch (BootstrapCommitUncertainException | DbalTransactionOutcomeUncertain) {
            $output->writeln('Bootstrap may have committed. Inspect this attempt before retrying.');

            return Command::FAILURE;
        } catch (Throwable) {
            $output->writeln('Bootstrap did not commit. Check the cause before running it again.');

            return Command::FAILURE;
        }

        $output->writeln('Pending Super Admin prepared. Delivery is handled separately.');

        return Command::SUCCESS;
    }
}
