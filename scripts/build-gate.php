<?php

declare(strict_types=1);

use Fight\Runtime\Native;
use Fight\Tooling\BuildPhases;
use Fight\Tooling\PlanningCommand;
use Fight\Tooling\VerificationSelection;
use SymfonyStarter\Runtime\Native as HostProcess;
use SymfonyStarter\Tooling\BuildSelection;
use SymfonyStarter\Tooling\PlanningPortfolio;

require_once getenv('FIGHT_PHP_TOOLING').'/bootstrap.php';
require_once __DIR__.'/PlanningPortfolio.php';
require_once __DIR__.'/BuildSelection.php';

/** Symfony owns application inputs, retained Unit coverage and the checkout-local cache pointer. */
final class BuildGate
{
    private const SCHEMA = 4;
    private readonly array $config;
    private string $applicationRoot;
    private string $pointer;
    private string $evidence;

    public function __construct(private readonly string $root)
    {
        $this->config = json_decode(Native::read($root.'/etc/local-tooling.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    /** Resolve only after full-lane admission; planning never needs a project command or Docker. */
    private function selectOutputs(): string
    {
        [$exit, $output] = Native::process(['./bin/exec', '--runtime-output'], $this->root, capture: true);
        Native::require($exit === 0, 'Cannot resolve the application output from the assigned project command');
        $managed = trim($output) !== '';
        if ($managed) {
            $selection = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
            $path = $selection['runtime_output'] ?? null;
            Native::require(($selection['checkout'] ?? null) === $this->root && is_string($path)
                && str_starts_with($path, '/') && Native::canonical($path) === $path && is_dir($path),
                'The selected runtime output is missing or does not match this checkout; use the original fight-project up');
            $this->applicationRoot = $path.'/symfony';
            Native::require(is_dir($this->applicationRoot.'/var'), 'Prepare the selected Symfony runtime before building');
        } else {
            $this->applicationRoot = $this->root;
        }
        $state = $this->applicationRoot.'/var';
        $this->pointer = $state.'/build.json';
        $this->evidence = $managed ? $state.'/build' : $this->root.'/.runs/build';
        return $state.'/build.lock';
    }

    private static function tree(string $path, ?Closure $exclude = null, array $parents = []): string
    {
        clearstatcache(true, $path);
        $info = @lstat($path);
        Native::require($info !== false && !isset($parents[$path]), 'Unreadable or cyclic build input: '.$path);
        $parents[$path] = true;
        $mode = $info['mode'] & 07777;
        if (is_link($path)) {
            $target = realpath($path);
            $link = @readlink($path);
            Native::require($target !== false && $link !== false, 'Cannot resolve build input link: '.$path);
            $value = ['link', $mode, $link, self::tree($target, parents: $parents)];
        } elseif (is_dir($path)) {
            $children = @scandir($path, SCANDIR_SORT_ASCENDING);
            Native::require(is_array($children), 'Cannot list build input: '.$path);
            $entries = [];
            foreach ($children as $child) {
                $entry = $path.'/'.$child;
                if ($child !== '.' && $child !== '..' && !($exclude !== null && $exclude($entry))) {
                    $entries[] = [$child, self::tree($entry, $exclude, $parents)];
                }
            }
            $value = ['directory', $mode, $entries];
        } else {
            Native::require(is_file($path), 'Special input file disables caching: '.$path);
            $hash = @hash_file('sha256', $path);
            Native::require(is_string($hash), 'Cannot hash build input: '.$path);
            $value = ['file', $mode, $hash];
        }
        return hash('sha256', Native::json($value));
    }

    private function source(): string
    {
        $outputs = $this->config['outputs'] ?? [];
        $exclude = function (string $path) use ($outputs): bool {
            $relative = substr($path, strlen($this->root) + 1);
            $parts = explode('/', $relative);
            if (in_array($parts[0], ['.git', '.runs', 'var', '.idea', '.vscode', '.DS_Store', 'graphify-out',
                '__pycache__', '.phpcs-cache', '.phpunit.cache', '.phpunit.result.cache', ...$outputs], true)
                || in_array($relative, ['config/reference.php', 'client/node_modules/.cache', 'client/node_modules/.vite-temp', ...$outputs], true)
                || in_array(basename($path), ['.DS_Store', '__pycache__'], true)) {
                return true;
            }
            return !is_link($path) && is_file($path) && BuildSelection::planningPath($relative);
        };
        $vendor = $this->applicationRoot.'/vendor';
        Native::require(is_file($vendor.'/autoload.php'), 'Installed dependencies are missing');
        $managed = $this->applicationRoot !== $this->root;
        $dependencies = $managed ? [$vendor, self::tree($vendor)] : null;
        [$exit, $index] = Native::process(['git', 'ls-files', '-z', '--', 'var', ...$outputs], $this->root, capture: true);
        Native::require($exit === 0, 'Cannot read tracked inputs under generated paths');
        $tracked = [];
        foreach (explode("\0", $index) as $name) {
            if ($name !== '') {
                $tracked[$name] = self::tree($this->root.'/'.$name);
            }
        }
        ksort($tracked, SORT_STRING);
        return hash('sha256', Native::json([self::tree($this->root, $exclude), $tracked, $dependencies]));
    }

    private function artifacts(): array
    {
        $artifacts = [];
        foreach ($this->config['outputs'] ?? [] as $name) {
            $artifact = $this->applicationRoot.'/'.$name;
            Native::require(is_file($artifact) && Native::canonical($artifact) === $artifact, 'Missing or aliased artifact: '.$name);
            $artifacts[$name] = self::tree($artifact);
        }
        return $artifacts;
    }

    private function fingerprint(): ?string
    {
        try {
            return $this->source();
        } catch (RuntimeException | JsonException $error) {
            printf("Build cache unavailable: %s; executing full gate\n", $error->getMessage());
            return null;
        }
    }

    private function reuse(string $fingerprint, string $planning): string
    {
        $pointer = json_decode(Native::read($this->pointer), true, flags: JSON_THROW_ON_ERROR);
        Native::require(($pointer['schema'] ?? null) === self::SCHEMA && is_string($pointer['receipt'] ?? null), 'Invalid original receipt');
        $receipt = $pointer['receipt'];
        Native::require(realpath($receipt) === $receipt && Native::beneath($receipt, $this->evidence), 'Invalid receipt path');
        $data = json_decode(Native::read($receipt), true, flags: JSON_THROW_ON_ERROR);
        Native::require(is_array($data) && ($data['verification_exit'] ?? null) === 0
            && ($data['cacheable'] ?? null) === true && ($data['schema_version'] ?? null) === self::SCHEMA, 'Invalid original receipt');
        Native::require(($pointer['receipt_sha256'] ?? null) === self::tree($receipt), 'Original receipt changed');
        Native::require(BuildPhases::qualifies($data, self::SCHEMA, $fingerprint), 'Source/dependencies/instructions changed');
        Native::require(($data['outputs'] ?? null) === $this->artifacts(), 'Generated artifacts changed or missing');
        Native::require(($data['log_sha256'] ?? null) === self::tree(dirname($receipt).'/build.log'), 'Original evidence changed');
        Native::require($fingerprint === $this->source(), 'Inputs changed during reuse checks');
        Native::require($planning === self::tree($this->root.'/planning'), 'Planning changed during reuse checks');
        return $receipt;
    }

    public function run(array $arguments): int
    {
        $hosted = $arguments === ['--ci'] ? BuildSelection::hostedSubject($this->root) : null;
        Native::require($hosted !== null || array_diff($arguments, ['--force', ...($this->config['build_options'] ?? [])]) === [],
            'Usage: ./bin/build [--force]');
        $force = in_array('--force', $arguments, true);
        $report = $force ? ['planning_only' => false, 'fallback' => 'Explicit --force.'] : BuildSelection::report($hosted);
        if ($report['planning_only']) {
            // The shared whitespace command attaches stderr directly; run it before writing the combined log.
            $whitespace = VerificationSelection::whitespace($report['comparison_base'], $report['candidate'], $hosted === null);
            printf("Verification lane: planning only (%s -> %s%s)\n", $report['comparison_base'], $report['candidate'],
                $hosted === null ? ' and pending changes' : '');
            $this->validatePlanning();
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
            echo 'GitHub Build subject: '.$hosted['head']."\n";
        }
        $scope = isset($report['comparison_base']) ? ' ('.$report['comparison_base'].' -> '.$report['candidate'].')' : '';
        echo 'Verification lane: full'.$scope.'. '.($report['fallback'] ?? 'Changes are not limited to eligible planning paths.')."\n";
        $lockPath = $this->selectOutputs();
        foreach ([$lockPath, $this->pointer, $this->evidence] as $path) {
            Native::require(!is_link($path) && Native::canonical($path) === $path, 'Aliased build state: '.$path);
        }
        Native::mkdir(dirname($lockPath));
        $lock = @fopen($lockPath, 'ab');
        Native::require(is_resource($lock), 'Cannot open checkout build lock');
        try {
            Native::require(flock($lock, LOCK_EX | LOCK_NB), 'Another build holds this checkout lock');
            return $this->locked($force, $hosted !== null);
        } finally {
            fclose($lock);
        }
    }

    private function clearPointer(): void
    {
        Native::require(!Native::exists($this->pointer) || (!is_link($this->pointer) && @unlink($this->pointer)), 'Cannot invalidate build pointer');
    }

    private function validatePlanning(): string
    {
        $planning = self::tree($this->root.'/planning');
        echo "\n[build] START Planning (host)\n";
        $status = PlanningCommand::validate([], (new PlanningPortfolio($this->root))->validate(...), 'Usage: ./bin/planning-check [--write]');
        Native::require($status === 0, 'Planning validation failed (exit '.$status.')');
        echo "[build] PASS Planning (host)\n";
        Native::require($planning === self::tree($this->root.'/planning'), 'Planning changed during validation');

        return $planning;
    }

    private function locked(bool $force, bool $hosted): int
    {
        if ($force || $hosted) {
            $this->clearPointer();
        }
        $planning = $this->validatePlanning();
        if ($hosted) {
            echo "\n[build] START Hosted file guard\n";
            HostProcess::run(['bash', 'scripts/check-host-file-guard.sh'], $this->root);
            echo "[build] PASS Hosted file guard\n";
            HostProcess::run(['cp', '-n', '.env.example', '.env'], $this->root);
            HostProcess::run(['./bin/prepare', '--gate-only'], $this->root);
        }
        $fingerprint = $this->fingerprint();
        $reason = $force ? 'Explicit --force' : ($hosted ? 'Hosted fresh gate' : 'No qualifying successful receipt');
        if (!$force && !$hosted && $fingerprint !== null && is_file($this->pointer)) {
            try {
                $receipt = $this->reuse($fingerprint, $planning);
                echo 'Planning validated freshly. Application gate reused: '.$receipt."\n";
                echo "Skipped: application preparation and fresh application checks (including Unit coverage generation).\n";
                return 0;
            } catch (RuntimeException | JsonException $error) {
                $reason = $error->getMessage();
            }
        }
        $this->clearPointer();
        echo 'Build cache miss: '.$reason."\n";
        Native::mkdir($this->evidence);
        $run = $this->evidence.'/'.gmdate('Ymd\THis\Z').'-'.getmypid();
        Native::require(@mkdir($run, 0700), 'Cannot create fresh build evidence directory');
        $path = $run.'/receipt.json';
        $log = $run.'/build.log';
        $gate = $this->config['gate'];
        $receipt = ['schema_version' => self::SCHEMA, 'command' => $gate, 'started' => microtime(true), 'exit' => null,
            'cache_miss' => $reason, 'tooling_pair' => getenv('FIGHT_TOOLING_PAIR')];
        Native::writePrivate($path, Native::json($receipt, JSON_PRETTY_PRINT)."\n", exclusive: true);
        $receipt['phases'][] = BuildPhases::run('Application gate', $gate, $log, fn (callable $write): int => $this->application($gate, $write));
        $receipt['finished'] = microtime(true);
        $status = $receipt['exit'] = $receipt['phases'][0]['exit'];
        $cacheable = $status === 0 && $fingerprint !== null;
        if ($cacheable) {
            try {
                Native::require($fingerprint === $this->source(), 'Build inputs changed during execution; no cache published');
                Native::require($planning === self::tree($this->root.'/planning'), 'Planning changed during execution; no cache published');
                $receipt += ['input_fingerprint' => $fingerprint, 'outputs' => $this->artifacts(), 'log_sha256' => self::tree($log),
                    'source_unchanged' => true, 'inputs_unchanged' => true];
            } catch (RuntimeException | JsonException $error) {
                $receipt['verification_error'] = $error->getMessage();
                fwrite(STDERR, 'Build verification incomplete: '.$error->getMessage()."\n");
                $status = 1;
                $cacheable = false;
            }
        }
        $receipt['verification_exit'] = $status;
        $receipt['result'] = $status === 0 ? 'pass' : 'fail';
        $receipt['cacheable'] = $cacheable;
        Native::writePrivate($path, Native::json($receipt, JSON_PRETTY_PRINT)."\n");
        if ($cacheable) {
            Native::writePrivate($this->pointer, Native::json(['schema' => self::SCHEMA,
                'receipt' => $path, 'receipt_sha256' => self::tree($path)])."\n");
        }
        echo 'Build receipt: '.$path."\n";
        return $status;
    }

    private function application(array $gate, callable $write): int
    {
        // Keep combined output in the existing original gate log, without buffering the whole suite.
        $process = @proc_open($gate, [STDIN, ['pipe', 'w'], ['redirect', 1]], $pipes, $this->root);
        Native::require(is_resource($process), 'Cannot start the application gate');
        try {
            while (!feof($pipes[1])) {
                $chunk = fread($pipes[1], 8192);
                Native::require(is_string($chunk), 'Cannot read application gate output');
                if ($chunk !== '') {
                    $write(false, $chunk);
                }
            }
            $status = proc_get_status($process);
        } finally {
            fclose($pipes[1]);
            $exit = proc_close($process);
        }
        if ($status['signaled']) {
            return 128 + $status['termsig'];
        }
        return $status['exitcode'] >= 0 ? $status['exitcode'] : ($exit >= 0 ? $exit : 1);
    }
}

try {
    exit((new BuildGate(dirname(__DIR__)))->run(array_slice($argv, 1)));
} catch (RuntimeException | JsonException | ValueError $error) {
    fwrite(STDERR, 'Build incomplete: '.$error->getMessage()."\n");
    exit(1);
}
