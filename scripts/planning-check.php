<?php

declare(strict_types=1);

use Fight\Tooling\PlanningCommand;
use SymfonyStarter\Tooling\PlanningPortfolio;

require_once getenv('FIGHT_PHP_TOOLING').'/bootstrap.php';
require_once __DIR__.'/PlanningPortfolio.php';

$arguments = array_slice($argv, 1);
if (in_array($arguments, [['--w'], ['--wr'], ['--wri'], ['--writ']], true)) {
    $arguments = ['--write'];
}
if ($arguments === ['--']) {
    $arguments = [];
}
exit(PlanningCommand::validate(
    $arguments,
    (new PlanningPortfolio(dirname(__DIR__)))->validate(...),
    'Usage: ./bin/planning-check [--write]'
));
