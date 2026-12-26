<?php

declare(strict_types=1);

use App\Adapter\Console\Account\BootstrapInvitationCommand;
use App\Adapter\Console\Account\BootstrapSuperAdminCommand;
use App\Adapter\Kernel;
use App\Migrations\Version20261225155833;
use Doctrine\Migrations\Metadata\Storage\TableMetadataStorage;
use Doctrine\Migrations\Tools\Console\Command\MigrateCommand;
use Doctrine\Migrations\Version\AlphabeticalComparator;
use Doctrine\Migrations\Version\Version;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Event\ConsoleErrorEvent;
use Symfony\Component\Console\Event\ConsoleEvent;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use SymfonyStarter\Runtime\VerifiedOrigin;

require_once __DIR__.'/Runtime/VerifiedOrigin.php';
require_once dirname(__DIR__).'/vendor/autoload_runtime.php';

return static function (array $context): Application {
    // Only the checkout's account readiness procedure writes this binding.
    $path = dirname(__DIR__).'/var/account/verified-origin';
    $_SERVER['APP_VERIFIED_ACCOUNT_ORIGIN'] = VerifiedOrigin::read($path) ?? '';
    $_SERVER['APP_ORIGIN'] ??= $_ENV['APP_ORIGIN'] ?? $_SERVER['APP_VERIFIED_ACCOUNT_ORIGIN'];

    $kernel = new Kernel($context['APP_ENV'], (bool) $context['APP_DEBUG']);
    $kernel->boot();
    $container = $kernel->getContainer();
    $bootstrap = static fn(ConsoleEvent $event): bool => in_array(
        $event->getCommand()?->getName(),
        [BootstrapSuperAdminCommand::NAME, BootstrapInvitationCommand::NAME],
        true
    );
    $dispatcher = $container->get('event_dispatcher');
    // Symfony's error and termination diagnostics can render the incoming argv.
    $dispatcher->addListener(ConsoleEvents::ERROR, static function (ConsoleErrorEvent $event) use ($bootstrap): void {
        if ($bootstrap($event)) {
            $event->setError(new RuntimeException('Bootstrap could not accept the command input. Use command help.'));
            $event->setExitCode(Command::INVALID);
            $event->stopPropagation();
        }
    }, PHP_INT_MAX);
    $dispatcher->addListener(ConsoleEvents::TERMINATE, static function (ConsoleTerminateEvent $event) use ($bootstrap): void {
        if ($bootstrap($event)) {
            $event->stopPropagation();
        }
    }, PHP_INT_MAX);
    $dispatcher->addListener(ConsoleEvents::COMMAND, static function (ConsoleCommandEvent $event) use ($container): void {
        if (!$event->getCommand() instanceof MigrateCommand) {
            return;
        }
        $input = $event->getInput();
        if ($input->getOption('configuration') !== null || $input->getOption('em') !== null || $input->getOption('conn') !== null) {
            throw new RuntimeException('Use the configured PostgreSQL account connection and migrations.');
        }

        // Doctrine initializes migration metadata before it checks or runs the baseline.
        $account = $container->get('doctrine')->getConnection('application');
        if ($account->fetchOne('SELECT current_schema()') !== 'public') {
            throw new RuntimeException('The PostgreSQL account migration requires the public schema.');
        }
        $relations = $account->fetchFirstColumn(<<<'SQL'
            SELECT relname FROM pg_catalog.pg_class
            WHERE relnamespace = 'public'::regnamespace AND relkind IN ('r', 'p', 'S', 'v', 'm', 'f')
            SQL);
        if ($relations === []) {
            return;
        }

        $metadata = new TableMetadataStorage($account, new AlphabeticalComparator());
        if (in_array('catalog_fences', $relations, true)
            && $metadata->getExecutedMigrations()->hasMigration(new Version(Version20261225155833::class))) {
            return;
        }

        throw new RuntimeException('The PostgreSQL account migration requires an empty schema or the installed account baseline.');
    });

    return new Application($kernel);
};
