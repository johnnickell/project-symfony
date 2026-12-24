<?php

declare(strict_types=1);

use Fight\Runtime\Native;
use Fight\Tooling\PlanningCommand;
use Fight\Tooling\VerificationSelection;
use SymfonyStarter\Runtime\Native as HostProcess;
use SymfonyStarter\Tooling\BuildSelection;
use SymfonyStarter\Tooling\PlanningPortfolio;

require_once getenv('FIGHT_PHP_TOOLING').'/bootstrap.php';
require_once __DIR__.'/PlanningPortfolio.php';
require_once __DIR__.'/BuildSelection.php';

function runBuildGate(string $root, array $arguments): int
{
    Native::require(in_array($arguments, [[], ['--full'], ['--ci']], true), 'Usage: ./bin/build [--full]');
    $hosted = $arguments === ['--ci'] ? BuildSelection::hostedSubject($root) : null;
    $report = $arguments === ['--full']
        ? ['planning_only' => false, 'fallback' => 'Explicit full-lane selection.']
        : BuildSelection::report($hosted);
    if ($report['planning_only']) {
        // Run the shared Git check before writing to a redirected combined log.
        $whitespace = VerificationSelection::whitespace($report['comparison_base'], $report['candidate'], $hosted === null);
        printf("Verification lane: planning only (%s -> %s%s)\n", $report['comparison_base'], $report['candidate'],
            $hosted === null ? ' and pending changes' : '');
    } else {
        if ($hosted !== null) {
            echo 'GitHub Build subject: '.$hosted['head']."\n";
        }
        $scope = isset($report['comparison_base']) ? ' ('.$report['comparison_base'].' -> '.$report['candidate'].')' : '';
        echo 'Verification lane: full'.$scope.'. '.($report['fallback'] ?? 'Changes are not limited to eligible planning paths.')."\n";
    }

    echo "\n[build] START Planning (host)\n";
    $status = PlanningCommand::validate([], (new PlanningPortfolio($root))->validate(...), 'Usage: ./bin/planning-check [--write]');
    if ($status !== 0) {
        fwrite(STDERR, 'Planning validation failed (exit '.$status.")\n");
        return $status;
    }
    echo "[build] PASS Planning (host)\n";

    if ($report['planning_only']) {
        Native::require($whitespace, 'Planning whitespace check failed');
        echo "[build] PASS Planning whitespace\n";
        echo "Skipped: application preparation, application checks and Unit coverage generation.\n";
        if ($hosted !== null) {
            echo "Skipped: hosted Docker file-guard check.\n";
            Native::require(file_put_contents((string) getenv('GITHUB_OUTPUT'), "lane=planning\n", FILE_APPEND) === 14,
                'Cannot report verified planning lane to GitHub');
        }
        return 0;
    }

    if ($hosted !== null) {
        echo "\n[build] START Hosted file guard\n";
        HostProcess::run(['bash', 'scripts/check-host-file-guard.sh'], $root);
        echo "[build] PASS Hosted file guard\n";
        HostProcess::run(['cp', '-n', '.env.example', '.env'], $root);
        HostProcess::run(['./bin/prepare', '--gate-only'], $root);
    }

    // Inherit the caller's output streams and pass through the application command's exit and signals.
    HostProcess::execute(['./bin/exec', 'php', 'scripts/build.php'], $root);
}

try {
    exit(runBuildGate(dirname(__DIR__), array_slice($argv, 1)));
} catch (RuntimeException | JsonException | ValueError $error) {
    fwrite(STDERR, 'Build incomplete: '.$error->getMessage()."\n");
    exit(1);
}
