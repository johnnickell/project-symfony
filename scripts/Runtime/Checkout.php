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
        public bool $enrolled = false,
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

        return new self($this->main, $this->path, $project, $this->entry, true);
    }

    private static function readLocator(string $main, string $path, string $project): ?array
    {
        $locator = $main.'/var/worktrees/'.$project.'/locator.json';
        Native::require(Native::canonical($locator) === $locator && !is_link($locator), 'Runtime locator alias refused');
        if (!Native::exists($locator)) {
            return null;
        }
        Native::require(is_file($locator), 'Expected a regular runtime locator');
        $record = Native::decode(Native::read($locator));
        Native::require(($record['path'] ?? null) === $path && ($record['project'] ?? null) === $project,
            'Locator identity mismatch');

        return $record;
    }

    public static function select(string $root, ?string $selector, bool $main = false, bool $removed = false): self
    {
        $entries = self::registrations($root);
        $safe = $entries[0]['path'];
        $selector ??= $main ? null : $root;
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
            Native::require(Native::canonical($path) === $path, 'Runtime locator alias refused');
        } else {
            $path = $entry['path'];
        }
        $override = getenv('COMPOSE_PROJECT_NAME');
        $project = $override !== false && $override !== '' ? $override
            : ($path === $safe ? self::MAIN_PROJECT : self::identity($path));
        Native::require(preg_match('/\A[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\z/D', $project) === 1,
            'COMPOSE_PROJECT_NAME must be one lowercase DNS label (letters, digits, hyphens)');

        if ($path !== $safe) {
            $fight = self::fightProject($safe, $path);
            if ((self::readLocator($safe, $path, $fight)['enrolled'] ?? false) === true) {
                Native::require($removed || $override === false || $override === '',
                    'Unset COMPOSE_PROJECT_NAME to use the recorded enrolled runtime');
                if ($override === false || $override === '') {
                    $project = $fight;
                }
            }
        }
        $record = self::readLocator($safe, $path, $project);
        if ($entry === null && $record !== null) {
            $entry = array_intersect_key($record, array_flip(['path', 'branch']));
        }

        return new self($safe, $path, $project, $entry, ($record['enrolled'] ?? false) === true);
    }

    public function isolated(): bool
    {
        return $this->path !== $this->main;
    }

    public function state(): string
    {
        $state = $this->main.'/var/worktrees/'.$this->project;
        Native::require(Native::canonical($state) === $state && !is_link($state), 'Runtime configuration alias refused');

        return $state;
    }

    public function locator(): string
    {
        $locator = $this->state().'/locator.json';
        Native::require(!is_link($locator) && (!Native::exists($locator) ||
            (is_file($locator) && self::readLocator($this->main, $this->path, $this->project) !== null)),
            'Runtime project locator belongs to another checkout');

        return $locator;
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
        $record = Native::json([...$this->entry, 'project' => $this->project,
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
        return Native::run(['git', 'rev-parse', '--path-format=absolute', '--git-common-dir'], $this->path, capture: true);
    }
}
