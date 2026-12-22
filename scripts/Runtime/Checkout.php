<?php

declare(strict_types=1);

namespace SymfonyStarter\Runtime;

use Fight\Tooling\CheckoutSelection;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final readonly class Checkout
{
    public const MAIN_PROJECT = 'project-symfony';

    private function __construct(
        public string $main,
        public string $path,
        public string $project,
        public ?array $entry,
        private string $runtimeState,
        public bool $enrolled = false,
        private bool $retiredState = false,
    ) {
    }

    public static function registrations(string $root, bool $deliveryDetails = false): array
    {
        $entries = [];
        $raw = Native::run(['git', 'worktree', 'list', '--porcelain', '-z'], $root, capture: true);
        foreach (explode("\0\0", $raw) as $block) {
            $fields = [];
            foreach (explode("\0", $block) as $line) {
                [$key, $value] = array_pad(explode(' ', $line, 2), 2, '');
                $fields[$key] = $value;
            }
            if (isset($fields['worktree'])) {
                $branch = $fields['branch'] ?? '';
                $entries[] = [
                    'path' => Native::canonical($fields['worktree']),
                    'branch' => str_starts_with($branch, 'refs/heads/') ? substr($branch, 11) : $branch,
                    ...($deliveryDetails ? ['registered_path' => $fields['worktree'], 'head' => $fields['HEAD'] ?? '',
                        'locked' => isset($fields['locked']), 'prunable' => isset($fields['prunable'])] : []),
                ];
            }
        }
        Native::require($entries !== [], 'No registered Git worktrees');

        return $entries;
    }

    public static function identity(string $path): string
    {
        return 'symfony-'.substr(hash('sha256', $path), 0, 12);
    }

    public static function fightProject(string $main, string $path): string
    {
        // Fight's native linked Compose identity, independent of the registered DNS hostname.
        return 'fight-wt-'.substr(hash('sha256', $main."\0".$path), 0, 12);
    }

    public function forIngress(): self
    {
        $project = $this->project;
        if ($this->isolated()) {
            $override = getenv('COMPOSE_PROJECT_NAME');
            Native::require($override === false || $override === '', 'Enrolled worktrees do not accept COMPOSE_PROJECT_NAME');
            $project = self::fightProject($this->main, $this->path);
        }

        $state = $project === $this->project ? $this->state() : self::locateState($this->main, $this->path, $project);

        return new self($this->main, $this->path, $project, $this->entry, $state, true);
    }

    public static function select(string $root, ?string $selector, bool $main = false, bool $removed = false, bool $finish = false): self
    {
        $entries = self::registrations($root, deliveryDetails: true);
        $safe = $entries[0]['path'];
        Native::require($entries[0]['registered_path'] === $safe, 'Aliased canonical registration refused');
        CheckoutSelection::main($root, $safe);
        $selector ??= $main ? null : Native::run(['git', 'rev-parse', '--show-toplevel'], $root, capture: true);
        $entry = $entries[0];
        if ($selector !== null) {
            $found = array_values(array_filter($entries, static fn (array $item): bool => in_array(
                $selector, [$item['path'], $item['branch'], basename($item['path'])], true
            )));
            Native::require(count($found) <= 1, 'Ambiguous worktree; use the exact registered path');
            $entry = $found[0] ?? null;
        }
        if ($entry === null) {
            Native::require($removed && str_starts_with($selector, '/'), 'Expected a registered worktree or exact retired absolute path');
            $path = $selector;
            Native::require(Native::canonical($path) === $path, 'Retired source path alias refused');
        } else {
            $path = $entry['path'];
            Native::require($entry['registered_path'] === $path, 'Aliased Git registration refused: '.$path);
            if (!$removed || Native::exists($path.'/.git')) {
                Native::require(Native::run(['git', 'rev-parse', '--show-toplevel'], $path, capture: true) === $path
                    && self::gitCommon($path) === self::gitCommon($safe), 'Selected worktree does not match the Git common directory');
            }
            $entry = array_intersect_key($entry, array_fill_keys(['path', 'branch'], true));
        }
        $override = getenv('COMPOSE_PROJECT_NAME');
        $project = $override !== false && $override !== '' ? $override
            : ($path === $safe ? self::MAIN_PROJECT : self::identity($path));
        Native::require(preg_match('/\A[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\z/D', $project) === 1,
            'COMPOSE_PROJECT_NAME must be one lowercase DNS label (letters, digits, hyphens)');

        if ($path !== $safe) {
            $fight = self::fightProject($safe, $path);
            $enrolled = new self($safe, $path, $fight, $entry, self::locateState($safe, $path, $fight));
            if (($enrolled->locatorRecord()['enrolled'] ?? false) === true) {
                Native::require($removed || $override === false || $override === '',
                    'Unset COMPOSE_PROJECT_NAME to use the recorded enrolled runtime');
                if ($override === false || $override === '') {
                    $project = $fight;
                }
            }
        }
        $recovery = $finish ? FinishRecovery::read($safe, $path) : null;
        if ($entry === null && $recovery !== null) {
            // The enrolled locator may already be unlinked. Never infer another project on recovery.
            Native::require(in_array($recovery['project'] ?? null, [self::identity($path), self::fightProject($safe, $path)], true),
                'Unqualified recorded finish project');
            $project = $recovery['project'];
        }
        $state = self::locateState($safe, $path, $project);
        $retiredState = $entry === null && $recovery !== null && $recovery['phase'] !== 'down' && !Native::exists($state);
        if ($retiredState) {
            Native::require(in_array($recovery['state'] ?? null, array_map(static fn (string $root): string => $root.'/'.$project,
                self::runtimeRegistries($safe)), true), 'Unqualified recorded finish settings path');
            $state = $recovery['state'];
        }
        $checkout = new self($safe, $path, $project, $entry, $state, retiredState: $retiredState);
        $record = $checkout->locatorRecord();
        if ($entry === null && $record !== null) {
            $entry = array_intersect_key($record, array_flip(['path', 'branch']));
        }

        return new self($safe, $path, $project, $entry, $state,
            ($record['enrolled'] ?? ($retiredState && $project === self::fightProject($safe, $path))) === true, $retiredState);
    }

    private static function locateState(string $main, string $path, string $project): string
    {
        [$legacyRoot, $siblingRoot] = self::runtimeRegistries($main);
        foreach ([$legacyRoot, $siblingRoot] as $root) {
            self::canonicalDirectory($root);
            self::canonicalDirectory($root.'/'.$project);
        }
        $legacy = $legacyRoot.'/'.$project;
        $sibling = $siblingRoot.'/'.$project;
        // Fight's separate cache pins the legacy layout but never owns the runtime locator.
        $legacyPresent = self::hasLegacyCache($main, $project) || is_dir($legacy);
        $siblingPresent = is_dir($sibling);
        $siblingSource = self::sourceLayout($main, $path) === 'sibling';
        Native::require(!$legacyPresent || !$siblingPresent, 'Competing runtime state for '.$project.'; retain all locations');
        Native::require(!$siblingPresent || $siblingSource, 'Sibling runtime has no matching source slot: '.$sibling);

        return $siblingSource && !$legacyPresent ? $sibling : $legacy;
    }

    public static function siblingRoot(string $main): string
    {
        return dirname($main).'/.worktrees/'.basename($main);
    }

    public static function sourceLayout(string $main, string $path): ?string
    {
        return match (dirname($path)) {
            $main.'/.runs/worktrees' => 'legacy',
            self::siblingRoot($main).'/source' => 'sibling',
            default => null,
        };
    }

    public static function runtimeRegistries(string $main): array
    {
        return [$main.'/var/worktrees', self::siblingRoot($main).'/runtime'];
    }

    public static function legacyCacheRoot(string $main): string
    {
        return $main.'/.runs/compose';
    }

    public static function hasLegacyCache(string $main, string $project): bool
    {
        $root = self::legacyCacheRoot($main);
        $cache = $root.'/'.$project;
        self::canonicalDirectory($root);
        self::canonicalDirectory($cache);
        foreach (['locator.json', 'override.yaml', 'down.json'] as $file) {
            Native::require(!Native::exists($cache.'/'.$file), 'Unexpected runtime configuration in legacy Compose cache; retain '.$cache);
        }

        return is_dir($cache);
    }

    public static function canonicalDirectory(string $path): void
    {
        Native::require(Native::canonical($path) === $path && (!Native::exists($path) || is_dir($path)),
            'Runtime directory alias or non-directory refused: '.$path);
        // realpath can preserve case aliases on a case-insensitive filesystem.
        if (is_dir($path)) {
            $names = @scandir(dirname($path), SCANDIR_SORT_NONE);
            Native::require(is_array($names) && in_array(basename($path), $names, true),
                'Runtime directory spelling mismatch: '.$path);
        }
    }

    public function isolated(): bool
    {
        return $this->path !== $this->main;
    }

    /** @return list<string> Read-only masks for a container binding this checkout at /app. */
    public function legacyWorktreeMask(): array
    {
        if ($this->isolated()) {
            return [];
        }
        $worktrees = $this->path.'/.runs/worktrees';
        self::canonicalDirectory($worktrees);
        // Create the mountpoint as the operator, not as the container user.
        Native::mkdir($worktrees);
        self::canonicalDirectory($worktrees);

        return ['/app/.runs/worktrees:ro'];
    }

    public function state(): string
    {
        $current = self::locateState($this->main, $this->path, $this->project);
        Native::require($current === $this->runtimeState || ($this->retiredState
            && !Native::exists($current) && !Native::exists($this->runtimeState)), 'Runtime location changed: '.$this->project);

        return $this->runtimeState;
    }

    public function locator(): string
    {
        $locator = $this->state().'/locator.json';
        $this->locatorRecord();

        return $locator;
    }

    public function locatorRecord(): ?array
    {
        $state = $this->state();
        $record = self::readLocator($this->main, $state, $this->project);
        Native::require($record === null || $record['path'] === $this->path,
            'Runtime project locator identity mismatch: '.$state.'/locator.json');

        return $record;
    }

    public static function readLocator(string $main, string $state, string $project): ?array
    {
        $locator = $state.'/locator.json';
        if (!Native::exists($locator)) {
            return null;
        }
        Native::require(!is_link($locator) && is_file($locator), 'Runtime locator alias or non-file refused: '.$locator);
        $record = Native::decode(Native::read($locator));
        Native::require(is_string($record['path'] ?? null) && ($record['project'] ?? null) === $project
            && ($record['state'] ?? $state) === $state, 'Runtime project locator identity mismatch: '.$locator);
        if (array_intersect(['main', 'runtime', 'identity'], array_keys($record)) !== []) {
            Native::require(($record['main'] ?? null) === $main && ($record['runtime'] ?? null) === $state
                && ($record['identity'] ?? null) === self::stateIdentity($state),
                'Replaced or moved runtime state: '.$state);
        }

        return $record;
    }

    private static function stateIdentity(string $state): array
    {
        self::canonicalDirectory($state);
        clearstatcache(true, $state);
        $info = @lstat($state);
        Native::require(is_array($info) && ($info['mode'] & 0170000) === 0040000, 'Missing runtime directory: '.$state);

        return [$info['dev'], $info['ino']];
    }

    public static function config(string $path): array
    {
        return Native::decode(Native::read($path.'/etc/local-tooling.json'));
    }

    public static function environment(): array
    {
        return array_filter(getenv(), static fn (string $key): bool => !str_starts_with($key, 'COMPOSE_'), ARRAY_FILTER_USE_KEY);
    }

    public static function resourceName(string $project, string $key): string
    {
        return $project.'_'.$key;
    }

    public static function volumeNames(string $project, array $keys): array
    {
        return array_map(static fn (string $key): string => self::resourceName($project, $key), $keys);
    }

    /** Reads the fixture's declared volumes even when its working copy is already gone */
    public function revisionVolumeKeys(string $oid, string $runner): array
    {
        $source = Native::run(['git', 'show', $oid.':compose.yaml'], $this->main, capture: true);
        $env = array_replace(self::environment(), ['FIGHT_PROJECT' => $this->project, 'HTTPS_PORT' => '18083']);

        return Native::lines(Native::run(['docker', 'compose', '--project-directory', $runner, '--project-name', $this->project,
            '--env-file', '/dev/null', '--file', '-', '--profile', '*', 'config', '--volumes'], $runner, $env, capture: true, input: $source));
    }

    /** A null recorded-ingress flag means this is not enrolled linked startup */
    public function compose(array $config, Docker $docker, bool $requireImageLabels, ?bool $recordedIngress = null): array
    {
        Native::require(is_dir($this->path), 'Selected source is absent');
        $containers = $docker->guard();
        $docker->ownedImages($containers, $requireImageLabels);
        $locator = $this->locator();
        $recovery = FinishRecovery::read($this->main, $this->path);
        Native::require(!isset($this->locatorRecord()['finish']) && ($recovery === null || $recovery['phase'] === 'complete'),
            'Finish is in progress; resume retirement before preparing this runtime');
        foreach (['vendor', 'var', 'client/node_modules', 'public/dist'] as $relative) {
            $base = $this->path.'/'.$relative;
            Native::require(!is_link($base) && Native::canonical($base) === $base && (!file_exists($base) || is_dir($base)),
                'Mutable tree must belong to this checkout: '.$relative);
            if (is_dir($base)) {
                $tree = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
                foreach ($tree as $file) {
                    Native::require(!$file->isLink() || Native::beneath(Native::canonical($file->getPathname()), $this->path),
                        'Mutable-tree symlink escapes this checkout');
                }
            }
        }
        $uid = (string) posix_getuid();
        $gid = (string) posix_getgid();
        $env = self::environment();
        $tokens = ['{project}' => $this->project, '{checkout}' => $this->path, '{uid}' => $uid, '{gid}' => $gid];
        foreach ($config['environment'] ?? [] as $key => $value) {
            $env[$key] = strtr($value, $tokens);
        }
        $env = array_replace($env, [
            'FIGHT_CHECKOUT' => $this->path, 'FIGHT_PROJECT' => $this->project, 'FIGHT_UID' => $uid,
            'FIGHT_GID' => $gid, 'FIGHT_WRITER_UID' => $uid, 'FIGHT_WRITER_GID' => $gid,
        ]);
        if ($this->enrolled) {
            $env['HTTPS_PORT'] = '18083'; // The base mapping is removed below, regardless of loopback settings.
        }
        $dotenv = $this->path.'/.env';
        Native::require(!is_link($dotenv), 'Compose environment must belong to this checkout');
        $command = ['docker', 'compose', '--project-directory', $this->path, '--project-name', $this->project,
            '--env-file', is_file($dotenv) ? $dotenv : '/dev/null', '--file', $this->path.'/compose.yaml'];
        $model = Native::query([...$command, '--profile', '*', 'config', '--format=json'], $this->path, $env);
        if ($recordedIngress !== null) {
            $volumeKeys = array_keys($model['volumes'] ?? []);
            if ($recordedIngress) {
                $docker->requireVolumesAbsent(self::volumeNames(self::identity($this->path), $volumeKeys));
            } else {
                $docker->requireNewIngressProject($volumeKeys);
            }
        }
        $labels = ['io.fight.checkout' => $this->path];
        $override = ["services:"];
        foreach ($model['services'] as $name => $value) {
            $settings = ['labels' => $labels];
            if (!empty($value['build'])) {
                $settings['image'] = $this->project.'-'.$name;
                $settings['build'] = ['labels' => ['com.docker.compose.project' => $this->project, ...$labels]];
            }
            foreach ($value['volumes'] ?? [] as $mount) {
                Native::require($mount['type'] !== 'bind' || Native::beneath(Native::canonical($mount['source']), $this->path),
                    'Source configuration references storage outside this checkout');
                if (!$this->isolated() && $mount['type'] === 'bind' && $mount['target'] === '/app'
                    && Native::canonical($mount['source']) === $this->path) {
                    $settings['tmpfs'] = $this->legacyWorktreeMask();
                }
            }
            if (($config['mount_git'] ?? true) && is_file($this->path.'/.git')) {
                $common = $this->commonGit();
                $settings['volumes'] = [['type' => 'bind', 'source' => $common, 'target' => $common, 'read_only' => true]];
            }
            $override[] = '  '.$name.':';
            if ($this->enrolled && $name === 'server') {
                $override[] = '    ports: !reset []';
            }
            foreach ($settings as $key => $setting) {
                $override[] = '    '.$key.': '.Native::json($setting);
            }
        }
        $resourceNames = ['volumes' => [], 'networks' => []];
        foreach (['volumes', 'networks'] as $group) {
            if (empty($model[$group])) {
                continue;
            }
            $override[] = $group.':';
            foreach ($model[$group] as $name => $value) {
                Native::require(empty($value['external']), 'Shared external resources require a separate operator');
                $resourceName = self::resourceName($this->project, $name);
                $resourceNames[$group][] = $resourceName;
                $override[] = '  '.$name.':';
                $override[] = '    name: '.Native::json($resourceName);
                $override[] = '    labels: '.Native::json($labels);
            }
        }
        $containers = $docker->guard($resourceNames['volumes'], $resourceNames['networks']);
        $state = $this->state();
        $location = ['state' => $state];
        if ($this->enrolled && $this->isolated()) {
            // Fight validates these native directory fields before retiring a binding.
            Native::mkdir($state);
            $location = ['main' => $this->main, 'runtime' => $state, 'identity' => self::stateIdentity($state)];
        }
        $record = Native::json([...$this->entry, 'project' => $this->project, ...$location,
            ...($this->enrolled ? ['enrolled' => true] : [])])."\n";
        if (!Native::exists($locator)) {
            Native::newFile($locator, $record);
        } elseif (Native::read($this->locator()) !== $record) {
            Native::writePrivate($locator, $record);
        }
        $file = $this->state().'/override.yaml';
        Native::require(!is_link($file), 'Runtime override alias refused');
        $rendered = implode("\n", $override)."\n";
        if (!is_file($file) || Native::read($file) !== $rendered) {
            Native::writePrivate($file, $rendered);
        }

        return [[...$command, '--file', $file], $env, $model, $containers];
    }

    public function commonGit(): string
    {
        return self::gitCommon($this->path);
    }

    private static function gitCommon(string $path): string
    {
        return Native::canonical(Native::run(['git', 'rev-parse', '--path-format=absolute', '--git-common-dir'], $path, capture: true));
    }
}
