<?php

declare(strict_types=1);

namespace App\Adapter\Account\Console;

use App\Application\Account\FirstAdmin;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Class BootstrapFirstAdminCommand
 *
 * Explicitly admits a local operator to invite the single configured administrator
 */
#[AsCommand('app:account:bootstrap', 'Invite the first administrator configured for this local checkout')]
final class BootstrapFirstAdminCommand extends Command
{
    /**
     * Constructs BootstrapFirstAdminCommand
     */
    public function __construct(private readonly FirstAdmin $firstAdmin, private readonly string $emailFile)
    {
        parent::__construct();
    }

    /**
     * @inheritDoc
     */
    protected function configure(): void
    {
        $this->addOption('confirm', null, InputOption::VALUE_NONE, 'Confirm the configured first administrator');
    }

    /**
     * @inheritDoc
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!$input->getOption('confirm')) {
            $output->writeln('First administrator bootstrap requires --confirm.');

            return Command::INVALID;
        }

        try {
            $address = @file_get_contents($this->emailFile, length: 256);
            if ($address === false || strlen($address) === 256) {
                $output->writeln('The local first administrator address is unavailable.');

                return Command::FAILURE;
            }

            $email = EmailAddress::fromString(trim($address));
            $this->firstAdmin->invite(EmailAddress::fromString($email->canonical()));
        } catch (Throwable) {
            $output->writeln('First administrator bootstrap did not complete. Keep the same configured address.');

            return Command::FAILURE;
        }

        $output->writeln('First administrator bootstrap recorded. Delivery is handled separately.');

        return Command::SUCCESS;
    }
}
