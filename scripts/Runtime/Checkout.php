<?php

declare(strict_types=1);

namespace SymfonyStarter\Runtime;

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

    public static function select(string $root, ?string $selector, bool $main = false, bool $removed = false): self
    {
        $entries = self::registrations($root, deliveryDetails: true);
        $safe = $entries[0]['path'];
        Native::require($entries[0]['registered_path'] === $safe
            && Native::run(['git', 'rev-parse', '--show-toplevel'], $safe, capture: true) === $safe
            && self::gitCommon($safe) === self::gitCommon($root), 'Canonical main does not match the Git common directory');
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

        $registries = self::runtimeRegistries($safe);
        $default = dirname($path) === self::siblingRoot($safe).'/source' ? $registries[1] : $registries[0];
        $states = self::existingStates($safe, $project);
        $state = $states[0] ?? $default.'/'.$project;
        $checkout = new self($safe, $path, $project, $entry, $state);
        $record = $checkout->locatorRecord();

        return $entry !== null || $record === null ? $checkout : new self($safe, $path, $project, $record, $state);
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
        return [$main.'/var/worktrees', self::siblingRoot($main).'/runtime', $main.'/.runs/compose'];
    }

    private static function existingStates(string $main, string $project): array
    {
        $states = [];
        foreach (self::runtimeRegistries($main) as $registry) {
            self::canonicalDirectory($registry);
            $state = $registry.'/'.$project;
            self::canonicalDirectory($state);
            if (is_dir($state)) {
                $states[] = $state;
            }
        }
        Native::require(count($states) <= 1, 'Competing runtime state for '.$project.'; retain all locations');

        return $states;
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

    public function state(): string
    {
        $states = self::existingStates($this->main, $this->project);
        Native::require($states === [] || $states === [$this->runtimeState], 'Runtime location changed: '.$this->project);

        return $this->runtimeState;
    }

    public function locator(): string
    {
        $locator = $this->state().'/locator.json';
        $this->readLocator($locator);

        return $locator;
    }

    public function locatorRecord(): ?array
    {
        return $this->readLocator($this->state().'/locator.json');
    }

    private function readLocator(string $locator): ?array
    {
        if (!Native::exists($locator)) {
            return null;
        }
        Native::require(!is_link($locator) && is_file($locator), 'Runtime locator alias or non-file refused: '.$locator);
        $record = Native::decode(Native::read($locator));
        Native::require(($record['path'] ?? null) === $this->path && ($record['project'] ?? null) === $this->project
            && ($record['state'] ?? dirname($locator)) === dirname($locator), 'Runtime project locator identity mismatch: '.$locator);

        return $record;
    }

    public static function config(string $path): array
    {
        return Native::decode(Native::read($path.'/etc/local-tooling.json'));
    }

    public static function environment(): array
    {
        return array_filter(getenv(), static fn (string $key): bool => !str_starts_with($key, 'COMPOSE_'), ARRAY_FILTER_USE_KEY);
    }

    public function compose(array $config, Docker $docker, bool $requireImageLabels): array
    {
        Native::require(is_dir($this->path), 'Selected source is absent');
        $containers = $docker->guard();
        $docker->ownedImages($containers, $requireImageLabels);
        $locator = $this->locator();
        Native::require(!isset($this->locatorRecord()['finish']), 'Finish is in progress; resume retirement before preparing this runtime');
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
        $dotenv = $this->path.'/.env';
        Native::require(!is_link($dotenv), 'Compose environment must belong to this checkout');
        $command = ['docker', 'compose', '--project-directory', $this->path, '--project-name', $this->project,
            '--env-file', is_file($dotenv) ? $dotenv : '/dev/null', '--file', $this->path.'/compose.yaml'];
        $model = Native::query([...$command, '--profile', '*', 'config', '--format=json'], $this->path, $env);
        $labels = ['io.fight.checkout' => $this->path];
        $override = ["services:"];
        foreach ($model['services'] as $name => $value) {
            $settings = ['labels' => $labels];
            if (!empty($value['build'])) {
                $settings['image'] = $this->project.'-'.$name;
                $settings['build'] = ['labels' => $labels];
            }
            foreach ($value['volumes'] ?? [] as $mount) {
                Native::require($mount['type'] !== 'bind' || Native::beneath(Native::canonical($mount['source']), $this->path),
                    'Source configuration references storage outside this checkout');
            }
            if (($config['mount_git'] ?? true) && is_file($this->path.'/.git')) {
                $common = $this->commonGit();
                $settings['volumes'] = [['type' => 'bind', 'source' => $common, 'target' => $common, 'read_only' => true]];
            }
            $override[] = '  '.$name.':';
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
                $resourceName = $this->project.'_'.$name;
                $resourceNames[$group][] = $resourceName;
                $override[] = '  '.$name.':';
                $override[] = '    name: '.Native::json($resourceName);
                $override[] = '    labels: '.Native::json($labels);
            }
        }
        $containers = $docker->guard($resourceNames['volumes'], $resourceNames['networks']);
        $record = Native::json([...$this->entry, 'project' => $this->project, 'state' => $this->state()])."\n";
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
