<?php

declare(strict_types=1);

namespace SymfonyStarter\Runtime;

use FilesystemIterator;
use RuntimeException;

/** Retires only a qualified delivery, application verification checkout or runtime-free fixture */
final class Removal
{
    private const DOWN_HOOK = '{{ primary_worktree_path }}/bin/down --worktree {{ worktree_path }}';

    public static function finish(string $root, Checkout $checkout, Docker $docker, string $oid, string $outcome, string $pr): int
    {
        $main = $checkout->main;
        $path = $checkout->path;
        Native::require($root === $main && $checkout->isolated() && !Native::beneath(getcwd(), $path),
            'Run finish from the canonical safe checkout, never on main or the current worktree');
        try {
            // Use the same non-discard teardown as bin/down, the only admitted Worktrunk removal hook.
            $docker->down(false, beforeConfigWrite: static function (array $retiring) use ($checkout, $outcome): void {
                $configRoot = self::checkFinishConfig($checkout);
                if (Native::exists($outcome)) {
                    self::survivingOutcome($outcome, [$checkout->state()]);
                }
                self::checkConfigConsumers($checkout, 'Teardown not run; no source or Git changes in this attempt', $retiring, allowMissing: $configRoot === null);
            });
            $docker->requireRetired();

            return self::finishSource($checkout, $docker, $oid, $outcome, $pr);
        } catch (RuntimeException $error) {
            throw new RuntimeException('Finish incomplete at '.$path.': '.$error->getMessage(), previous: $error);
        }
    }

    public static function finishQa(string $root, Checkout $checkout, Docker $docker, string $oid): int
    {
        $path = $checkout->path;
        $main = $checkout->main;
        Native::require(preg_match('/\A[0-9a-f]{40}(?:[0-9a-f]{24})?\z/D', $oid) === 1
            && preg_match('/\Aqa-(task-[0-9]{5})-'.preg_quote($oid, '/').'\z/D', basename($path), $parts) === 1
            && dirname($path) === $main.'/.runs/worktrees' && Native::canonical($path) === $path,
            'Expected an exact qa-task-NNNNN-FULL_OID path under the canonical .runs/worktrees and its full OID');
        $runner = array_column(Checkout::registrations($main), null, 'path')[$root]['branch'] ?? '';
        Native::require(!Native::beneath($root, $path) && !Native::beneath(getcwd(), $path)
            && ($root === $main || str_starts_with($runner, 'feature/'.$parts[1].'-')),
            'Run finish-qa from canonical main or a surviving registered feature checkout for the same TASK');

        try {
            return self::finishSource($checkout, $docker, $oid, qaBranch: 'qa/'.$parts[1].'/'.$oid, runner: $root);
        } catch (RuntimeException $error) {
            throw new RuntimeException('QA retirement incomplete at '.$path.': '.$error->getMessage(), previous: $error);
        }
    }

    private static function finishSource(Checkout $checkout, Docker $docker, string $oid, ?string $outcome = null, ?string $pr = null,
        ?string $qaBranch = null, ?string $runner = null): int
    {
        $main = $checkout->main;
        $path = $checkout->path;
        $state = $checkout->state();
        $configRoot = self::checkFinishConfig($checkout);
        $locator = $checkout->locator();
        $parent = $main.'/.runs/worktrees';
        Native::require(dirname($path) === $parent && Native::canonical($path) === $path,
            'Expected an exact canonical worktree below '.$parent);
        $entries = static fn (): array => Checkout::registrations($main, deliveryDetails: true);
        $entry = array_column($entries(), null, 'path')[$path] ?? null;
        $source = SourceProtection::deliveryRoot($path);
        $absent = ['project' => $checkout->project, 'eligible_closeout' => true, 'source_absent' => true,
            'registration_absent' => true, 'runtime_absent' => true, 'config_absent' => true];
        $qaVolumes = [];
        $qaVolumeNames = [];
        if ($qaBranch !== null) {
            $standard = Checkout::identity($path);
            $qaAlternate = $checkout->project === $standard ? Checkout::fightProject($main, $path) : $standard;
            $volumeKeys = $checkout->revisionVolumeKeys($oid, $runner);
            $qaVolumes = [
                $qaAlternate => Checkout::volumeNames($qaAlternate, $volumeKeys),
                $checkout->project => Checkout::volumeNames($checkout->project, $volumeKeys),
            ];
            $qaVolumeNames = array_merge(...array_values($qaVolumes));
            self::qaRuntime($checkout, $docker, $qaBranch, $qaAlternate, $qaVolumes);
        }
        if ($entry === null && $source === null) {
            if ($qaBranch !== null) {
                Native::require(self::refOid($main, 'refs/heads/'.$qaBranch) === $oid
                    && !in_array($qaBranch, array_column($entries(), 'branch'), true), 'No exact surviving QA ref, or it is checked out elsewhere');
            }
            if ($configRoot !== null && @scandir($state) === ['.', '..']) {
                // An interruption after unlinking the locator leaves no ref identity. Only rmdir is eligible.
                Native::require(!in_array($path, array_column($entries(), 'path'), true) && !Native::exists($path)
                    && Native::canonical($path) === $path && self::checkFinishConfig($checkout) === $configRoot,
                    'Source, registration or empty generated config changed: '.$state);
                self::checkConfigConsumers($checkout, 'Runtime, source and registration absent; no source or Git changes in this attempt');
                Native::require(@rmdir($state), 'Source and registration absent; cannot retire empty generated config: '.$state);
                Native::require(!Native::exists($state), 'Generated config remains: '.$state);
            }
            if (!Native::exists($state)) {
                echo Native::json([...$absent, 'already_absent' => true, 'branch_outcome' => $qaBranch === null ? 'not_observed' : 'retained',
                    ...($qaBranch === null ? [] : ['ref' => 'refs/heads/'.$qaBranch, 'retained_oid' => $oid])])."\n";
                return 0;
            }
        }
        $record = is_file($locator) ? Native::decode(Native::read($locator)) : [];
        $started = $record['finish'] ?? null;
        $branch = $entry['branch'] ?? $record['branch'] ?? '';
        Native::require($qaBranch === null
            ? str_starts_with($branch, 'feature/') && preg_match('/\A[0-9a-f]{40}(?:[0-9a-f]{24})?\z/D', $oid) === 1
            : $branch === $qaBranch, 'Exact published feature branch or purpose-created QA ref and full OID required');
        $ref = 'refs/heads/'.$branch;
        $recheck = static function (bool $registered, bool $present, bool $refPresent) use ($entries, $main, $path, $branch, $ref, $oid): void {
            $current = array_column($entries(), null, 'path');
            $match = $current[$path] ?? null;
            Native::require($registered === ($match !== null) && ($match === null || ($match['registered_path'] === $path
                && $match['branch'] === $branch && $match['head'] === $oid && !$match['locked'])),
                'Exact Git registration changed, is aliased or is locked');
            foreach ($current as $other => $registration) {
                Native::require($other === $path || ($registration['branch'] !== $branch && !Native::beneath($other, $path)),
                    'Another worktree uses the ref or is below the source: '.$other);
            }
            Native::require($present === Native::exists($path) && Native::canonical($path) === $path,
                'Exact source path changed');
            Native::require(self::refOid($main, $ref) === ($refPresent ? $oid : ''), 'Exact local ref changed: '.$ref);
        };
        $refPresent = self::refOid($main, $ref) !== '';
        $recheck($entry !== null, $source !== null, $refPresent);
        Native::require(($entry !== null ? $refPresent : $source === null) && ($qaBranch === null || $refPresent),
            'Source/ref/registration mismatch; retain remaining state');
        if ($started === null) {
            Native::require($entry !== null && !$entry['prunable'] && $source !== null,
                'No qualified start for the partial checkout; retain source/ref/config');
            $admin = self::linkedAdmin($checkout);
        } else {
            Native::require(is_array($started) && ($started['oid'] ?? null) === $oid && ($record['branch'] ?? null) === $branch
                && ($record['project'] ?? null) === $checkout->project && ($source === null || ($started['source'] ?? null) === $source)
                && is_string($started['admin'] ?? null), 'Original finish identity does not match this path/ref/OID');
            $admin = $started['admin'];
            if ($entry !== null) {
                Native::require(self::adminOwns($checkout, $admin), 'Missing original linked Git administration');
                if (Native::exists($path.'/.git')) {
                    Native::require(self::linkedAdmin($checkout) === $admin, 'Linked Git administration changed: '.$path.'/.git');
                }
            }
        }
        // Native rm may unlink the gitfile even when removal fails elsewhere. Inspect the actual target on retry.
        $targetEnv = $source !== null && !Native::exists($path.'/.git')
            ? array_replace(getenv(), ['GIT_DIR' => $admin, 'GIT_WORK_TREE' => $path]) : null;
        if ($qaBranch === null) {
            $refStorage = Native::lines(Native::run(['git', 'rev-parse', '--path-format=absolute',
                '--git-path', $ref, '--git-path', 'logs/'.$ref, '--git-path', 'packed-refs', '--git-path', 'reftable'], $main, capture: true));
            Native::require(count($refStorage) === 4, 'Cannot locate local Git ref storage');
            $retirementTargets = [$path, $state, $admin, ...$refStorage];
            $evidence = self::survivingOutcome($outcome, $retirementTargets);
            self::published($main, $oid, $ref, $pr);
        } else {
            Native::require(Native::run(['git', 'for-each-ref', '--format=%(upstream)', '--', $ref], $main, capture: true) === '',
                'QA ref has an upstream; retain source and runtime');
            if ($runner !== $main) {
                self::hooks($main, $runner, false);
            }
            if ($source !== null) {
                self::qaSource($path, $targetEnv, $started !== null);
            }
        }
        if ($source !== null) {
            SourceProtection::deliveryMounts($path, $main);
            SourceProtection::deliveryTree($path, $source['device']);
        }
        if ($qaBranch !== null) {
            self::hooks($main, $source === null ? $main : $path, false, $targetEnv);
            if ($configRoot !== null) {
                $docker->down(true, beforeConfigWrite: static function (array $retiring) use ($checkout, $docker, $qaBranch,
                    $qaAlternate, $qaVolumes, $source, $state, $configRoot, $recheck, $entry, $targetEnv, $started): void {
                    Native::require(self::checkFinishConfig($checkout) === $configRoot, 'Generated config directory changed: '.$state);
                    self::qaRuntime($checkout, $docker, $qaBranch, $qaAlternate, $qaVolumes);
                    $recheck($entry !== null, $source !== null, true);
                    self::checkConfigConsumers($checkout, 'Teardown not run', $retiring);
                    if ($source !== null) {
                        SourceProtection::checkConsumers($checkout->path, $checkout->main, $retiring, resolveParentReferences: true);
                        self::qaSource($checkout->path, $targetEnv, $started !== null);
                    }
                }, volumeNames: $qaVolumes[$checkout->project]);
            }
            Ingress::requireRetiredBinding($checkout, $admin);
        }
        if ($source !== null) {
            SourceProtection::checkConsumers($path, $main, resolveParentReferences: true);
        }
        self::hooks($main, $source === null ? $main : $path, false, $targetEnv);
        $docker->requireRetired($qaVolumeNames);
        Native::require(self::checkFinishConfig($checkout) === $configRoot, 'Generated config directory changed: '.$state);
        self::checkConfigConsumers($checkout, 'Runtime retired; no source or Git changes in this attempt', allowMissing: $configRoot === null);
        if ($qaBranch === null) {
            Native::require(self::survivingOutcome($outcome, $retirementTargets) === $evidence, 'Required outcome changed: '.$outcome);
        } else {
            foreach ([$state.'/down.json', $state.'/override.yaml'] as $file) {
                Native::require(!Native::exists($file) || @unlink($file), 'Cannot retire QA runtime configuration: '.$file);
            }
        }
        if ($source !== null) {
            if ($started === null) {
                $record = ['path' => $path, 'branch' => $branch, 'project' => $checkout->project,
                    ...($checkout->enrolled ? ['enrolled' => true] : []), 'finish' => ['oid' => $oid, 'source' => $source, 'admin' => $admin]];
                $json = Native::json($record)."\n";
                if (Native::exists($locator)) {
                    Native::writePrivate($locator, $json);
                } else {
                    Native::newFile($locator, $json);
                }
                $configRoot = self::checkFinishConfig($checkout);
            }
            $recheck(true, true, true);
            if ($qaBranch !== null) {
                self::qaSource($path, $targetEnv, $started !== null);
                Ingress::requireRetiredBinding($checkout, $admin);
                $docker->requireVolumesAbsent($qaVolumeNames);
            }
            SourceProtection::deliveryMounts($path, $main);
            $names = @scandir($parent, SCANDIR_SORT_NONE);
            Native::require(is_array($names) && in_array(basename($path), $names, true) && SourceProtection::deliveryRoot($path) === $source,
                'Source directory identity or exact spelling changed: '.$path);
            $boundary = PHP_OS_FAMILY === 'Darwin' ? '-x' : '--one-file-system';
            try {
                [$exit, , $error] = Native::process(['/bin/rm', '-r', $boundary, '--', $path], $main, capture: true, noInput: true);
            } catch (RuntimeException $error) {
                throw new RuntimeException('Runtime retired; native removal may be partial; Git registration, ref and config not retired. '
                    .$error->getMessage(), previous: $error);
            }
            if ($exit !== 0 || $error !== '' || Native::exists($path)) {
                $detail = $error === '' ? '' : '; native stderr (escaped): '.addcslashes(rtrim($error, "\n"), "\\\0..\37\177..\377");
                throw new RuntimeException('Runtime retired; native removal may be partial (exit '.$exit.'); Git registration, ref and config not retired'.$detail);
            }
        }
        if ($entry !== null) {
            $recheck(true, false, true);
            [$exit] = Native::process(['git', 'worktree', 'remove', '--', $path], $main, capture: true);
            Native::require($exit === 0, 'Source is absent; inspect exact Git registration, local ref and retained config (Git exit '.$exit.')');
        }
        $recheck(false, false, $refPresent);
        if ($refPresent && $qaBranch === null) {
            [$exit] = Native::process(['git', 'update-ref', '--no-deref', '-d', $ref, $oid], $main, capture: true);
            Native::require($exit === 0, 'Source and registration are absent; compare-delete of '.$ref.' failed (Git exit '.$exit.'); config retained');
        }
        $recheck(false, false, $qaBranch !== null);
        $docker->requireRetired($qaVolumeNames);
        Native::require(self::checkFinishConfig($checkout) === $configRoot,
            'Source and registration absent; generated config directory changed: '.$state);
        if ($configRoot !== null) {
            self::checkConfigConsumers($checkout, 'Runtime, source and registration absent');
        }
        foreach ([$state.'/down.json', $state.'/override.yaml', $locator] as $file) {
            Native::require(!Native::exists($file) || @unlink($file), 'Source and registration absent; cannot retire generated config: '.$file);
        }
        Native::require(!Native::exists($state) || @rmdir($state),
            'Source and registration absent; cannot retire generated config directory: '.$state);
        Native::require(!Native::exists($state), 'Generated config remains: '.$state);
        if ($qaBranch === null) {
            Native::require(self::survivingOutcome($outcome, $retirementTargets) === $evidence,
                'Retirement targets are absent, but the required outcome changed: '.$outcome);
        }
        echo Native::json([...$absent, 'ref' => $ref,
            'branch_outcome' => $qaBranch !== null ? 'retained' : ($refPresent ? 'deleted' : 'already_absent'),
            ...($qaBranch === null ? [] : ['retained_oid' => $oid])])."\n";

        return 0;
    }

    /** @param list<string> $retirementTargets */
    private static function survivingOutcome(string $outcome, array $retirementTargets): array
    {
        clearstatcache(true);
        $absolute = str_starts_with($outcome, '/') ? $outcome : getcwd().'/'.$outcome;
        $info = @stat($absolute);
        Native::require(realpath($absolute) === $absolute && is_array($info) && ($info['mode'] & 0170000) === 0100000,
            'Required outcome must be an existing, unaliased file: '.$outcome);
        // Compare physical ancestors as well as names, including case aliases on macOS.
        $ancestors = [];
        for ($path = $absolute; $path !== '/'; $path = dirname($path)) {
            $entry = @stat($path);
            Native::require(is_array($entry), 'Cannot verify required outcome path: '.$path);
            $ancestors[] = [$entry['dev'], $entry['ino']];
        }
        foreach ($retirementTargets as $target) {
            $entry = @stat($target);
            Native::require(!Native::beneath($absolute, $target)
                && ($entry === false || !in_array([$entry['dev'], $entry['ino']], $ancestors, true)),
                'Required outcome would not survive retirement of '.$target.': '.$outcome);
        }

        return [$info['dev'], $info['ino']];
    }

    private static function linkedAdmin(Checkout $checkout): string
    {
        $path = $checkout->path;
        Native::require(is_file($path.'/.git') && !is_link($path.'/.git')
            && Native::run(['git', 'rev-parse', '--show-toplevel'], $path, capture: true) === $path, 'Not the exact linked checkout: '.$path);
        $admin = Native::run(['git', 'rev-parse', '--absolute-git-dir'], $path, capture: true);
        Native::require(self::adminOwns($checkout, $admin), 'Foreign or aliased linked Git administration: '.$admin);

        return $admin;
    }

    private static function adminOwns(Checkout $checkout, string $admin): bool
    {
        $common = Native::run(['git', 'rev-parse', '--path-format=absolute', '--git-common-dir'], $checkout->main, capture: true);

        return dirname($admin) === $common.'/worktrees' && Native::canonical($admin) === $admin && !is_link($admin.'/gitdir')
            && rtrim(Native::read($admin.'/gitdir'), "\n") === $checkout->path.'/.git';
    }

    private static function refOid(string $main, string $ref): string
    {
        $rows = Native::lines(Native::run(['git', 'for-each-ref', '--format=%(refname) %(objectname) %(symref)', '--', $ref], $main, capture: true));
        foreach ($rows as $row) {
            [$name, $oid, $symbolic] = array_pad(explode(' ', $row, 3), 3, '');
            if ($name === $ref) {
                Native::require($symbolic === '', 'Symbolic local ref retained: '.$ref);
                return $oid;
            }
        }

        return '';
    }

    private static function checkFinishConfig(Checkout $checkout): ?array
    {
        $state = $checkout->state();
        SourceProtection::deliveryMounts($state, $checkout->main);
        foreach ([$checkout->main.'/var', dirname($state)] as $parent) {
            SourceProtection::deliveryRoot($parent);
        }
        $root = SourceProtection::deliveryRoot($state);
        if ($root === null) {
            return null;
        }
        foreach (new FilesystemIterator($state, FilesystemIterator::SKIP_DOTS) as $entry) {
            $info = @lstat($entry->getPathname());
            Native::require(in_array($entry->getFilename(), ['down.json', 'override.yaml', 'locator.json'], true)
                && is_array($info) && ($info['mode'] & 0170000) === 0100000 && $info['uid'] === posix_getuid()
                && $info['dev'] === $root['device'] && $info['nlink'] === 1,
                'Unqualified generated config retained: '.$entry->getPathname());
        }
        Native::require(SourceProtection::deliveryRoot($state) === $root, 'Generated config directory changed: '.$state);

        return $root;
    }

    private static function qaRuntime(Checkout $checkout, Docker $docker, string $branch, string $alternate, array $volumeNames): void
    {
        $state = $checkout->state();
        $locator = $checkout->locator();
        Native::require(!Native::exists(dirname($state).'/'.$alternate), 'Alternate runtime state remains; retain it and ask the runtime owner');
        $docker->requireProjectAbsent($alternate, $volumeNames[$alternate]);
        $docker->requireNoAlternateLocators();
        $owner = $checkout->path.'/var/local-runtime/project';
        if (Native::exists($owner)) {
            Native::require(is_file($owner) && Native::canonical($owner) === $owner && Native::read($owner) === $checkout->project."\n",
                'Checkout-local runtime state belongs to an unknown or different project');
        }
        if (!Native::exists($locator)) {
            Native::require(!Native::exists($state) && !Native::exists(dirname($owner)) && !Native::exists($checkout->path.'/var/account'),
                'Unlocated QA runtime state; retain it for the runtime owner');
            $docker->requireProjectAbsent($checkout->project, $volumeNames[$checkout->project]);
            $docker->requireRetired();
            return;
        }
        $record = Native::decode(Native::read($locator));
        Native::require(($record['branch'] ?? null) === $branch && array_diff(array_keys($record), ['path', 'branch', 'project', 'enrolled', 'finish']) === [],
            'QA locator does not identify the exact disposable branch or contains unknown state');
        $cleanup = $state.'/down.json';
        Native::require(!Native::exists($cleanup) || Native::read($cleanup) === Native::json(['services' => (object) [], 'name' => $checkout->project])."\n",
            'Unexpected contents in generated QA down configuration; retain it');
    }

    private static function qaSource(string $path, ?array $env, bool $retry): void
    {
        $git = static function (array $args) use ($path, $env): string {
            [$status, $result] = Native::process(['git', '-c', 'core.fsmonitor=false', ...$args], $path, $env, capture: true);
            Native::require($status === 0, 'Cannot qualify QA source (Git '.implode(' ', array_slice($args, 0, 2)).', exit '.$status.'); dirty or unknown source retained');

            return $result;
        };
        $git(['diff-index', '--cached', '--quiet', 'HEAD', '--']);
        $git(['diff-files', '--quiet', ...($retry ? ['--diff-filter=ACMRTUXB'] : []), '--']);
        Native::require(preg_match('/(?:\A|\x00)[a-zS] /', $git(['ls-files', '-v', '-z'])) === 0,
            'QA index hides source changes; retain source');
        Native::require($git(['ls-files', '--others', '--exclude-standard', '-z']) === '', 'Untracked QA output remains; retain source');
        foreach (explode("\0", $git(['ls-files', '--others', '--ignored', '--exclude-standard', '-z'])) as $file) {
            Native::require($file === '' || preg_match('~\A(?:vendor|client/node_modules|public/dist|var/(?:cache|log|reports/coverage)|\.phpunit\.cache)/~', $file) === 1
                || preg_match('~\A(?:\.env(?:\.local)?|config/reference\.php|var/account/(?:admin/mysql-root|mysql-app|(?:csrf|auth|access|delivery)\.key|verified-origin)|var/local-runtime/(?:project|edge\.conf|gateway\.conf|(?:redis|hub-publisher|hub-subscriber)\.key|tls/(?:leaf|key)\.pem|(?:Composer lock install|npm lock install)\.input))\z~D', $file) === 1,
                'Unknown ignored QA output remains; retain source and inspect ignored Git paths');
        }
    }

    /** @param list<string> $retiring */
    private static function checkConfigConsumers(Checkout $checkout, string $progress, array $retiring = [], bool $allowMissing = false): void
    {
        $state = $checkout->state();
        try {
            SourceProtection::checkConsumers($state, $checkout->main, $retiring, $allowMissing, resolveParentReferences: true);
        } catch (RuntimeException $error) {
            throw new RuntimeException($progress.'. No further changes to generated config at '.$state.': '.$error->getMessage(), previous: $error);
        }
    }

    public static function fixture(string $root, string $selector, string $oid): int
    {
        $checkout = Checkout::select($root, $selector, removed: true);
        $teardown = static function () use ($checkout): void {
            $main = $checkout->main;
            $project = Checkout::identity($checkout->path);
            Native::require(!$checkout->enrolled, 'Enrolled runtime locator remains; use the owning teardown');
            Native::require(Native::run(['git', 'remote'], $main, capture: true) === '',
                'Runtime-free fixture must be a local generated repository without remotes');
            foreach (array_unique([$main, $checkout->path]) as $directory) {
                foreach (['bin/down', 'compose.yaml', 'compose.yml', 'docker-compose.yaml', 'docker-compose.yml'] as $name) {
                    Native::require(!Native::exists($directory.'/'.$name),
                        'Runtime-free fixture has an application lifecycle declaration; use its owning teardown');
                }
            }
            foreach ([$main.'/var/worktrees/'.$project, $main.'/.runs/compose/'.$project] as $state) {
                Native::require(!Native::exists($state), 'Runtime-free fixture has generated runtime state; use its owning teardown');
            }
            $docker = new Docker($checkout, $main, []);
            foreach (['containers', 'volumes', 'networks'] as $kind) {
                Native::require($docker->ids($kind, $project) === [], 'Runtime-free fixture has native project '.$kind.'; use its owning teardown');
            }
            foreach (Native::lines(Native::run(['docker', 'image', 'ls', '--format', '{{.Repository}}:{{.Tag}}'], $main, capture: true)) as $tag) {
                Native::require(!str_starts_with($tag, $project.'-'), 'Runtime-free fixture has task image tags; use its owning teardown');
            }
            $builders = Native::lines(Native::run(['docker', 'buildx', 'ls', '--format', '{{.Name}}'], $main, capture: true));
            $cache = Native::run(['docker', 'volume', 'ls', '-q', '--filter', 'name=^buildx_buildkit_'.$project.'0_state$'], $main, capture: true);
            Native::require(!in_array($project, $builders, true) && $cache === '', 'Runtime-free fixture has a task builder/cache; use its owning teardown');
        };

        return self::removeFixture($root, $checkout, $oid, $teardown);
    }

    private static function hooks(string $main, string $path, bool $fixture, ?array $targetEnv = null): void
    {
        foreach (array_unique([$main, $path]) as $directory) {
            foreach (['pre-remove', 'post-remove'] as $phase) {
                $inventory = Native::run(['wt', 'hook', 'show', $phase, '--format=json'], $directory,
                    $directory === $main ? null : $targetEnv, capture: true);
                Native::require(str_starts_with($inventory, '['), 'Worktrunk hook inventory unavailable');
                $hooks = Native::decode($inventory);
                foreach ($hooks as $hook) {
                    Native::require(!$fixture && $phase === 'pre-remove' && ($hook['type'] ?? null) === $phase
                        && ($hook['source'] ?? null) === 'project' && ($hook['name'] ?? null) === 'runtime'
                        && ($hook['template'] ?? null) === self::DOWN_HOOK,
                        'Unqualified Worktrunk '.$phase.' hook in '.($directory === $main ? 'canonical' : 'target').
                        ' context; source retained'.($fixture ? ', runtime absence qualified' : ''));
                }
            }
        }
    }

    private static function removeFixture(string $root, Checkout $checkout, string $oid, callable $teardown): int
    {
        $path = $checkout->path;
        $main = $checkout->main;
        $project = Checkout::identity($path);
        $state = $main.'/var/worktrees/'.$project;
        Native::require($root === $main, 'Run source removal from canonical safe checkout');
        $teardown();
        $entry = $checkout->entry;
        $registered = static fn (): bool => in_array($path, array_column(Checkout::registrations($main), 'path'), true);
        $absent = ['project' => $project, 'eligible_closeout' => true, 'source_absent' => true,
            'registration_absent' => true, 'runtime_absent' => true, 'config_absent' => true];
        if ($entry === null) {
            Native::require(!Native::exists($state), 'Unlocated generated configuration remains; inspect exact state, never infer retirement');
            Native::require(!Native::exists($path) && !$registered(), 'No locator; original source path/registration must remain absent');
            echo Native::json([...$absent, 'already_absent' => true, 'branch_outcome' => 'not_observed'])."\n";
            return 0;
        }
        Native::require($path !== $main && $path !== getcwd(), 'Main/current checkout is never disposable; runtime qualification completed');
        $branch = $entry['branch'];
        Native::require(!str_starts_with($branch, 'qa/'), 'Runtime-free fixture mode cannot remove a QA-purpose ref');
        $ref = $branch === '' ? null : 'refs/heads/'.$branch;
        $present = $registered();
        Native::require($present === file_exists($path), 'Source path/registration mismatch; inspect partial effects');
        $refOid = static function () use ($main, $ref): string {
            if ($ref !== null) {
                $rows = Native::lines(Native::run(['git', 'for-each-ref', '--format=%(refname) %(objectname)', $ref], $main, capture: true));
                foreach ($rows as $row) {
                    [$name, $oid] = explode(' ', $row, 2);
                    if ($name === $ref) {
                        return $oid;
                    }
                }
            }

            return '';
        };
        $complete = static function (string $branchOutcome = 'already_absent') use ($branch, $main, $path, $oid, $ref, $refOid, $state, $teardown, $absent): int {
            $retained = $branchOutcome === 'retained_unmerged' ? $oid : null;
            $check = static function () use ($main, $path, $branch, $retained, $refOid): void {
                $entries = Checkout::registrations($main);
                Native::require(!Native::exists($path) && !in_array($path, array_column($entries, 'path'), true)
                    && ($branch === '' || !in_array($branch, array_column($entries, 'branch'), true)),
                    'Worktrunk retained/recreated source or registered owner; inspect actual outcome, never force');
                Native::require($refOid() === ($retained ?? ''), 'Worktrunk ref postcondition changed; source/config closeout incomplete');
            };
            $check();
            $teardown();
            $check();
            Native::require(Native::canonical($state) === $state && !is_link($state), 'Runtime state alias refused');
            if (is_dir($state)) {
                self::removeState($state);
            }
            echo Native::json([...$absent, 'ref' => $ref, 'branch_outcome' => $branchOutcome, 'retained_oid' => $retained])."\n";

            return 0;
        };
        if (!$present && $refOid() === '') {
            return $complete();
        }
        $checkSource = static function () use ($main, $path, $branch, $ref, $refOid, $present, $entry, $oid): void {
            $entries = array_column(Checkout::registrations($main), null, 'path');
            if ($present) {
                Native::require(($entries[$path] ?? null) === $entry, 'Source registration changed before removal');
                Native::require(Native::run(['git', 'rev-parse', 'HEAD'], $path, capture: true) === $oid,
                    'Source OID changed; unique work retained');
                Native::require(Native::run(['git', 'status', '--porcelain', '--untracked-files=all'], $path, capture: true) === '',
                    'Dirty/unique source retained');
                Native::require(Native::run(['git', 'ls-files', '--others', '--ignored', '--exclude-standard'], $path, capture: true) === '',
                    'Ignored/private output remains; dispose only known temporary output after consumers end');
            } else {
                Native::require(!Native::exists($path) && !isset($entries[$path]), 'Absent source path/registration changed before removal');
                Native::require(!in_array($branch, array_column($entries, 'branch'), true),
                    'Surviving ref is checked out in a registered worktree; source/ref retained');
            }
            if ($ref !== null) {
                Native::require($refOid() === $oid, 'Exact source ref/OID changed; unique work retained');
            }
            Native::run(['git', 'merge-base', '--is-ancestor', $oid, 'HEAD'], $main);
        };
        $checkSource();
        $help = Native::run(['wt', 'remove', '--help'], $main, capture: true);
        foreach (['--yes', '--foreground', '--format'] as $option) {
            Native::require(str_contains($help, $option), 'Installed Worktrunk lacks qualified noninteractive removal support');
        }
        if ($present) {
            SourceProtection::check($path, $main);
        }
        $checkSource();
        self::hooks($main, $present ? $path : $main, true);
        $teardown();
        $checkSource();
        $target = $present ? $path : $branch;
        Native::require($target !== '', 'No exact native removal target');
        [$exit, $out] = Native::process(['wt', 'remove', '--foreground', '--format=json', '--yes', '--', $target],
            $main, capture: true, timeout: 120, noInput: true);
        Native::require($exit === 0, 'Worktrunk removal failed; inspect partial effects without force');
        $results = Native::decode($out);
        Native::require(array_is_list($results) && count($results) === 1 && is_array($results[0]),
            'Unknown Worktrunk removal result; inspect partial effects');
        $actual = $results[0];
        Native::require(($actual['kind'] ?? null) === ($present ? 'worktree' : 'branch_only') && ($actual['branch'] ?? null) === $branch
            && array_key_exists('branch_checked_out_at', $actual) && $actual['branch_checked_out_at'] === null
            && ($present ? ($actual['path'] ?? null) === $path : array_key_exists('detached_worktree', $actual)
                && $actual['detached_worktree'] === null && is_bool($actual['pruned'] ?? null))
            && in_array($actual['branch_outcome'] ?? null, ['deleted', 'retained_unmerged'], true),
            'Unqualified Worktrunk removal outcome; inspect actual source/ref/registration, never force');

        return $complete($actual['branch_outcome']);
    }

    private static function published(string $main, string $oid, ?string $ref, string $pr): void
    {
        Native::require($ref !== null && str_starts_with($ref, 'refs/heads/'), 'Exact owned full remote ref required');
        $origin = Native::run(['git', 'remote', 'get-url', 'origin'], $main, capture: true);
        Native::require(preg_match('~\A(?:git@github\.com:|https://github\.com/)([^/]+/[^/]+?)(?:\.git)?\z~D', $origin, $matches) === 1,
            'Supported exact GitHub origin required for publication proof');
        Native::require(preg_match('~\Ahttps://github\.com/'.preg_quote($matches[1], '~').'/pull/[1-9][0-9]*\z~D', $pr) === 1,
            'Exact origin-owned PR required');
        $proof = Native::query(['gh', 'pr', 'view', $pr, '--json', 'url,state,isDraft,headRefName,headRefOid,baseRefName,mergedAt,mergeCommit'], $main);
        Native::require($proof['url'] === $pr && $proof['headRefOid'] === $oid && $proof['headRefName'] === substr($ref, 11)
            && $proof['baseRefName'] === 'develop', 'Live PR repository/base/head identity mismatch');
        $remote = [];
        foreach (Native::lines(Native::run(['git', 'ls-remote', '--symref', 'origin', 'HEAD', 'refs/heads/develop', $ref],
            $main, capture: true)) as $line) {
            [$value, $name] = explode("\t", $line, 2);
            $remote[$name][] = $value;
        }
        $base = $remote['refs/heads/develop'][0] ?? '';
        Native::require(($remote['HEAD'] ?? []) === ['ref: refs/heads/develop', $base] && $base !== '',
            'Live origin default does not match develop');
        if ($proof['state'] === 'OPEN') {
            Native::require(!$proof['isDraft'], 'Draft evidence publication is not delivery completion');
            Native::require(($remote[$ref] ?? []) === [$oid], 'Published source unavailable or changed');
        } else {
            Native::require($proof['state'] === 'MERGED' && !empty($proof['mergedAt']) && !empty($proof['mergeCommit']['oid']),
                'PR not delivered; preserve local source');
            Native::run(['git', 'merge-base', '--is-ancestor', $proof['mergeCommit']['oid'], $base], $main);
        }
    }

    private static function removeState(string $directory): void
    {
        foreach (new FilesystemIterator($directory, FilesystemIterator::SKIP_DOTS) as $entry) {
            $path = $entry->getPathname();
            if ($entry->isDir() && !$entry->isLink()) {
                self::removeState($path);
            } else {
                Native::require(unlink($path), 'Cannot remove owned runtime output');
            }
        }
        Native::require(rmdir($directory), 'Cannot remove owned runtime directory');
    }
}
