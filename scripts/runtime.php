<?php

declare(strict_types=1);

use SymfonyStarter\Runtime\Checkout;
use SymfonyStarter\Runtime\Docker;
use SymfonyStarter\Runtime\FinishRecovery;
use SymfonyStarter\Runtime\Ingress;
use SymfonyStarter\Runtime\Native;
use SymfonyStarter\Runtime\Removal;
use SymfonyStarter\Runtime\Startup;

require_once getenv('FIGHT_PHP_TOOLING').'/bootstrap.php';
foreach (['Native', 'Checkout', 'Docker', 'Ingress', 'VerifiedOrigin', 'Startup', 'FinishRecovery'] as $component) {
    require_once __DIR__.'/Runtime/'.$component.'.php';
}

umask(0077);
set_error_handler(static function (int $level): bool {
    if ((error_reporting() & $level) === 0) {
        return true;
    }
    throw new UnexpectedValueException('Invalid native configuration or result; inspect privately');
});

/** Unknown Compose operations may start services. Admit only known exceptions during a database hold. */
function composeMayStartDatabase(array $arguments): bool
{
    $verb = array_shift($arguments);
    if ($verb === 'run') {
        // Compose takes run options before the service and treats the rest as its command.
        $flags = [];
        while (in_array($arguments[0] ?? '', ['--rm', '--no-deps', '-T'], true)) {
            $flags[] = array_shift($arguments);
        }
        return !in_array('--no-deps', $flags, true) || !in_array($arguments[0] ?? '', ['api', 'assets', 'cli'], true);
    }

    return !in_array($verb, ['build', 'config', 'cp', 'down', 'events', 'exec', 'images', 'kill', 'logs', 'ls',
        'pause', 'port', 'ps', 'pull', 'rm', 'stop', 'top', 'version', 'wait'], true);
}

/** Runs a container-safe PHP command exactly once after selecting a compatible application CLI. */
function portablePhp(Checkout $checkout, Docker $docker, string $image, array $arguments): never
{
    $path = $checkout->path;
    $probe = ['-r', 'exit(PHP_SAPI === "cli" && PHP_VERSION_ID >= 80514 && PHP_VERSION_ID < 80600 '
        .'&& extension_loaded("ctype") && extension_loaded("simplexml") ? 0 : 1);'];
    $compatible = static fn (array $prefix): bool => Native::process([...$prefix, ...$probe], $path,
        capture: true, timeout: 30, noInput: true)[0] === 0;
    foreach (explode(PATH_SEPARATOR, getenv('PATH') ?: '') as $directory) {
        $candidate = $directory.'/php';
        if (!str_starts_with($directory, '/') || !is_file($candidate) || !is_executable($candidate)) {
            continue;
        }
        if ($compatible([$candidate])) {
            Native::execute([$candidate, ...$arguments], $path);
        }
        break; // Do not pick a second system PHP outside the shell's selected order.
    }
    $running = $docker->portablePhpContainer();
    if ($running !== null) {
        $prefix = ['docker', 'exec', '-i', '--workdir', '/app', $running, 'php'];
        if ($compatible($prefix)) {
            Native::execute([...$prefix, ...$arguments], $path);
        }
    }
    Native::require(preg_match('~\Aphp:[^@]+@sha256:[0-9a-f]{64}\z~D', $image) === 1,
        'No approved immutable application PHP image configured');
    Native::require(!str_contains($path, ','), 'Checkout path cannot be represented as a Docker bind mount');
    $prefix = ['docker', 'run', '--rm', '-i', '--pull', 'never', '--network', 'none',
        '--user', posix_getuid().':'.posix_getgid(), '--workdir', '/app',
        '--mount', 'type=bind,source='.$path.',target=/app,readonly'];
    foreach ($checkout->legacyWorktreeMask() as $mask) {
        array_push($prefix, '--tmpfs', $mask);
    }
    array_push($prefix, $image, 'php');
    Native::require($compatible($prefix), 'No compatible PHP 8.5.14-or-newer 8.5 CLI; prepare the approved application image: '.$image);
    Native::execute([...$prefix, ...$arguments], $path);
}

/** Selects the checkout and dispatches the host command without loading the application */
function runRuntime(array $arguments): int
{
    $root = dirname(__DIR__);
    $action = array_shift($arguments);
    $values = match ($action) {
        'up' => ['worktree', 'task'],
        'finish' => ['worktree', 'outcome', 'published-oid', 'pr'],
        'finish-qa' => ['worktree', 'oid'],
        'remove-runtime-free-fixture' => ['root', 'worktree', 'published-oid'],
        'down', 'inspect', 'docker', 'image-name', 'selection', 'portable-php' => ['worktree'],
        default => [],
    };
    $flags = match ($action) {
        'up' => ['build-only', 'gate-only', 'logs'],
        'down' => ['volumes'],
        default => [],
    };
    $help = 'Usage: bin/runtime {up|down|inspect|docker|image-name|finish|finish-qa}';
    if (in_array($action, ['--help', '-h'], true)) {
        echo $help."\n";
        return 0;
    }
    Native::require(in_array($action, ['up', 'down', 'inspect', 'docker', 'image-name', 'finish', 'finish-qa', 'selection',
        'ingress-supplier', 'remove-runtime-free-fixture', 'portable-php'], true), $help);
    $options = [];
    $positionals = [];
    while (($argument = array_shift($arguments)) !== null) {
        if ($argument === '--' || ($action === 'docker' && !str_starts_with($argument, '-'))) {
            $positionals = [...$positionals, ...($argument === '--' ? [] : [$argument]), ...$arguments];
            break;
        }
        if (in_array($argument, ['-h', '--help'], true)) {
            echo $action === 'finish-qa' ? "Usage: bin/runtime finish-qa --worktree /absolute/path --oid FULL_OID\n"
                : 'Usage: bin/runtime '.$action.' '.implode(' ', array_map(static fn (string $key): string => '[--'.$key.']', [...$values, ...$flags]))."\n";
            return 0;
        }
        if (!str_starts_with($argument, '-')) {
            $positionals[] = $argument;
            continue;
        }
        [$key, $value] = array_pad(explode('=', substr($argument, 2), 2), 2, null);
        if (in_array($key, $values, true)) {
            $value ??= array_shift($arguments);
            Native::require($value !== null && $value !== '' && !str_starts_with($value, '--'), 'Missing value for --'.$key);
            Native::require(!in_array($action, ['up', 'finish', 'finish-qa'], true) || !isset($options[$key]), 'Repeat selection refused: --'.$key);
            $options[$key] = $value;
        } else {
            Native::require($value === null && in_array($key, $flags, true), 'Unknown runtime option: '.$argument);
            $options[$key] = true;
        }
    }
    Native::require(match ($action) {
        'docker', 'portable-php' => $positionals !== [],
        'image-name' => count($positionals) === 1 && preg_match('/\A[a-zA-Z0-9-]*[a-zA-Z0-9][a-zA-Z0-9-]*\z/D', $positionals[0]) === 1,
        default => $positionals === [],
    }, 'Unexpected or missing runtime arguments');
    if ($action === 'ingress-supplier') {
        echo Native::json(Ingress::supplier())."\n";
        return 0;
    }
    $selector = $options['worktree'] ?? null;
    if ($action === 'remove-runtime-free-fixture') {
        Native::require(isset($options['root'], $options['worktree'], $options['published-oid']), 'Missing exact fixture root, checkout or OID');
        require_once __DIR__.'/Runtime/SourceProtection.php';
        require_once __DIR__.'/Runtime/Removal.php';
        return Removal::fixture($options['root'], $selector, $options['published-oid']);
    }
    if ($action === 'finish') {
        foreach (['worktree', 'outcome', 'published-oid', 'pr'] as $key) {
            Native::require(isset($options[$key]), 'finish requires --worktree, --outcome, --published-oid and --pr');
        }
        $override = getenv('COMPOSE_PROJECT_NAME');
        Native::require($override === false || $override === '', 'Retire an explicit project override separately before finish');
        foreach (['GIT_DIR', 'GIT_WORK_TREE', 'GIT_COMMON_DIR', 'GIT_NAMESPACE'] as $key) {
            Native::require(getenv($key) === false || getenv($key) === '', 'Unset '.$key.' before finish; Git must select the exact repository');
        }
    }
    if ($action === 'finish-qa') {
        Native::require(isset($selector, $options['oid']), 'finish-qa requires --worktree and --oid');
        Native::require(getenv('COMPOSE_PROJECT_NAME') === false || getenv('COMPOSE_PROJECT_NAME') === '',
            'Retire an explicit project override separately before finish-qa');
        foreach (array_keys(getenv()) as $key) {
            Native::require(!str_starts_with($key, 'GIT_'), 'Unset '.$key.' before finish-qa; Git must select the exact repository and index');
        }
    }
    Native::require(!isset($options['volumes']) || $selector !== null, 'Explicit volume retirement requires --worktree');
    Native::require(count(array_intersect_key($options, array_flip(['gate-only', 'build-only', 'logs']))) <= 1,
        '--build-only, --gate-only and --logs are mutually exclusive');
    Native::require(!isset($options['gate-only'], $options['task']), 'Fight selection does not apply to gate-only preparation');
    $finish = in_array($action, ['finish', 'finish-qa'], true);
    $checkout = Checkout::select($root, $selector,
        main: in_array($action, ['up', 'down'], true), removed: in_array($action, ['down', 'finish', 'finish-qa'], true), finish: $finish);
    $buildOnly = isset($options['build-only']);
    $gateOnly = isset($options['gate-only']);
    $fullStartup = $action === 'up' && !$buildOnly && !$gateOnly;
    $ingress = null;
    if ($action === 'up' && !$gateOnly) {
        Native::require($selector !== null || $root === $checkout->main,
            'Select a checkout explicitly with --worktree when running up from a linked checkout');
        if (!$buildOnly || isset($options['task'])) {
            $ingress = Ingress::resolve($checkout, $selector, $options['task'] ?? null);
        }
    }
    if ($action === 'selection') {
        echo Native::json(['main' => $checkout->main, 'checkout' => $checkout->path])."\n";
        return 0;
    }
    if ($action === 'image-name') {
        echo $checkout->project.'-'.$positionals[0]."\n";
        return 0;
    }
    $config = Checkout::config($root);
    $gateway = [];
    $recordedIngress = null;
    if ($fullStartup) {
        Native::require(!$checkout->enrolled || $ingress !== null,
            'The recorded enrolled runtime requires its exact Fight binding; ask the enrollment operator');
        if ($ingress !== null) {
            if ($checkout->isolated()) {
                $recordedIngress = $checkout->enrolled;
            }
            $checkout = $checkout->forIngress();
            $gateway = $ingress->gatewayEnvironment();
            $ingress->recheck($checkout);
        }
    }
    $docker = new Docker($checkout, $root, $config);
    if ($action === 'portable-php') {
        portablePhp($checkout, $docker, $config['portable_php_image'] ?? '', $positionals);
    }
    if ($action === 'down') {
        $docker->down(isset($options['volumes']));
        return 0;
    }
    if ($finish) {
        Native::require($selector === $checkout->path && $checkout->isolated(), 'Finish requires the exact original isolated worktree path');
        $lock = FinishRecovery::lock($checkout->main, $checkout->path);
        require_once __DIR__.'/Runtime/SourceProtection.php';
        require_once __DIR__.'/Runtime/Removal.php';
        try {
            return $action === 'finish-qa'
                ? Removal::finishQa($root, $checkout, $docker, $options['oid'])
                : Removal::finish($root, $checkout, $docker, $options['published-oid'], $options['outcome'], $options['pr']);
        } finally {
            fclose($lock);
        }
    }
    $requireLabels = false;
    $composeStartup = false;
    if ($action === 'docker') {
        if ($positionals[0] !== 'compose') {
            if ($positionals[0] === 'ps') {
                $docker->guard();
                array_splice($positionals, 1, 0, ['--filter', 'label=com.docker.compose.project='.$checkout->project]);
            } elseif ($positionals[0] === 'run') {
                $docker->guard();
                $labels = ['--label', 'com.docker.compose.project='.$checkout->project, '--label', 'io.fight.checkout='.$checkout->path];
                if (($config['mount_git'] ?? true) && is_file($checkout->path.'/.git')) {
                    $common = $checkout->commonGit();
                    array_push($labels, '--mount', 'type=bind,source='.$common.',target='.$common.',readonly');
                }
                array_splice($positionals, 1, 0, $labels);
            }
            Native::execute(['docker', ...$positionals], $root);
        }
        $index = 1;
        while (($positionals[$index] ?? '') === '--profile' && isset($positionals[$index + 1])) {
            $index += 2;
        }
        $verb = $positionals[$index] ?? '';
        Native::require($verb !== '' && !str_starts_with($verb, '-'),
            'Compose project and files are selected by the wrapper, not native global flags');
        $requireLabels = !in_array($verb, ['config', 'exec', 'images', 'logs', 'port', 'ps', 'top'], true);
        $composeStartup = composeMayStartDatabase(array_slice($positionals, $index));
    }
    if (($fullStartup || $composeStartup) && !$checkout->isolated() && $checkout->project === Checkout::MAIN_PROJECT) {
        $former = Checkout::identity($checkout->main);
        Native::require(!$docker->accountDatabaseExists($former),
            'Existing database uses project '.$former.'; reconcile both stacks before changing names. Inspect from main: '
            .'COMPOSE_PROJECT_NAME='.$former.' ./bin/runtime inspect; COMPOSE_PROJECT_NAME='.Checkout::MAIN_PROJECT.' ./bin/runtime inspect');
    }
    if ($fullStartup) {
        if ($checkout->isolated()) {
            $legacy = Checkout::fightProject($checkout->main, $checkout->path);
            Native::require($legacy === $checkout->project || !$docker->accountDatabaseExists($legacy),
                'Existing database uses project '.$legacy.'; reconcile its state before choosing a new project');
        } elseif (!in_array($checkout->project, [Checkout::MAIN_PROJECT, Checkout::identity($checkout->main)], true)) {
            Native::require(!$docker->accountDatabaseExists(Checkout::MAIN_PROJECT),
                'Existing database uses project '.Checkout::MAIN_PROJECT.'; reconcile its state before choosing a new project');
        }
    }
    [$command, $env, $model, $containers] = $checkout->compose($config, $docker, $requireLabels, $recordedIngress);
    if ($action === 'docker') {
        Native::execute([...$command, ...array_slice($positionals, 1)], $checkout->path, $env);
    }
    if ($action === 'inspect') {
        echo Native::json(['checkout' => $checkout->path, 'project' => $checkout->project, 'resources' => $docker->resources()])."\n";
        return 0;
    }
    foreach (Checkout::config($checkout->path)['directories'] ?? [] as $directory) {
        Native::mkdir($checkout->path.'/'.$directory);
    }
    $startup = new Startup($checkout, $command, $env);
    if ($buildOnly || $gateOnly) {
        $startup->images($gateOnly);
    } else {
        foreach ($docker->ids('networks') as $network) {
            $name = Native::run(['docker', 'network', 'inspect', '--format', '{{.Name}}', $network], $checkout->main, capture: true);
            Native::require($name !== $checkout->project.'_support-network',
                'Legacy support network remains; use ordinary ./bin/down for this checkout before starting the two-network stack');
        }
        $startup->start($model['services']['server'], $containers,
            in_array($checkout->project.'_account-database', $docker->ids('volumes'), true), $docker, $ingress, $gateway);
    }
    if (isset($options['logs'])) {
        Native::execute([...$command, 'logs', '--follow'], $checkout->path, $env);
    }
    return 0;
}

try {
    exit(runRuntime(array_slice($argv, 1)));
} catch (RuntimeException | UnexpectedValueException $error) {
    fwrite(STDERR, 'Runtime incomplete: '.$error->getMessage()."\n");
    exit(1);
} catch (JsonException | TypeError | ValueError) {
    fwrite(STDERR, "Runtime incomplete: invalid native configuration or result; inspect privately.\n");
    exit(1);
}
