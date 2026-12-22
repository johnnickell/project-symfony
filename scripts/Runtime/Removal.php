<?php

declare(strict_types=1);

namespace SymfonyStarter\Runtime;

use Fight\Tooling\Provider;
use FilesystemIterator;
use RuntimeException;

/** Retires only a qualified delivery, application verification checkout or runtime-free fixture */
final class Removal
{
    private const DOWN_HOOK = '{{ primary_worktree_path }}/bin/down --worktree {{ worktree_path }}';
    private const array DEPENDENCY_ROOTS = ['client/node_modules', 'vendor'];

    public static function finish(string $root, Checkout $checkout, Docker $docker, string $oid, string $outcome, string $pr): int
    {
        $main = $checkout->main;
        $path = $checkout->path;
        Native::require($root === $main && $checkout->isolated() && !Native::beneath(getcwd(), $path),
            'Run finish from the canonical safe checkout, never on main or the current worktree');
        try {
            $codex = self::deliveryLayout($checkout);
            Native::require(preg_match('/\A[0-9a-f]{40}(?:[0-9a-f]{24})?\z/D', $oid) === 1, 'Full published OID required');
            return self::finishSource($checkout, $docker, $oid, $outcome, $pr, $codex);
        } catch (RuntimeException $error) {
            throw new RuntimeException('Finish incomplete at '.$path.': '.$error->getMessage(), previous: $error);
        }
    }

    /** Returns whether the exact delivery path needs Codex's stricter publication and cleanliness checks. */
    private static function deliveryLayout(Checkout $checkout): bool
    {
        $path = $checkout->path;
        $main = $checkout->main;
        Native::require(Native::canonical($path) === $path, 'Exact canonical delivery source required');
        if (Checkout::sourceLayout($main, $path) !== null) {
            foreach ([dirname($path, 2), dirname($path), $path] as $directory) {
                Checkout::canonicalDirectory($directory);
            }
            return false;
        }
        $home = posix_getpwuid(posix_getuid())['dir'] ?? null;
        Native::require(is_string($home) && str_starts_with($home, '/'), 'Current user home cannot be resolved');
        $managed = Native::canonical($home).'/.codex/worktrees';
        Native::require(dirname($path, 2) === $managed,
            'Worktree is not in a supported delivery layout: '.$path);
        foreach ([dirname($managed), $managed, dirname($path), $path] as $directory) {
            Checkout::canonicalDirectory($directory);
            SourceProtection::deliveryRoot($directory);
        }
        Native::require(basename($path) === basename(self::originRepository($main)), 'Codex checkout repository name does not match origin');

        return true;
    }

    private static function requireIdleGit(string $admin): void
    {
        foreach (['index.lock', 'HEAD.lock', 'MERGE_HEAD', 'CHERRY_PICK_HEAD', 'REVERT_HEAD', 'BISECT_START',
            'rebase-merge', 'rebase-apply', 'sequencer'] as $operation) {
            Native::require(!Native::exists($admin.'/'.$operation), 'Git operation in progress; Codex source retained');
        }
    }

    private static function requireCodexClean(Checkout $checkout, string $admin, string $oid, int $device, bool $allowMissing = false): void
    {
        $path = $checkout->path;
        clearstatcache(true);
        self::requireIdleGit($admin);
        Native::require(($allowMissing && !Native::exists($path.'/.git')) || self::linkedAdmin($checkout) === $admin,
            'Original linked Git pointer cannot be verified; Codex source retained');
        $index = $admin.'/index';
        $info = @lstat($index);
        Native::require(is_array($info) && ($info['mode'] & 0170000) === 0100000, 'Original Codex index cannot be verified');
        $git = ['git', '--no-optional-locks', '--no-replace-objects', '--git-dir='.$admin, '--work-tree='.$path];
        $env = array_replace(getenv(), ['GIT_INDEX_FILE' => $index, 'GIT_NO_LAZY_FETCH' => '1']);
        [$exit, $common, $error] = Native::process([...$git, 'rev-parse', '--path-format=absolute', '--git-common-dir'],
            $path, $env, capture: true);
        Native::require($exit === 0 && $error === '' && rtrim($common, "\n") === dirname($admin, 2),
            'Original Codex Git common directory cannot be verified');
        [$exit, , $error] = Native::process([...$git, 'diff-index', '--cached', '--quiet', '--no-ext-diff',
            '--ignore-submodules=none', $oid, '--'], $path, $env, capture: true);
        Native::require($exit === 0 && $error === '', 'Original Codex index differs from publication or cannot be verified');
        [$exit, $tree, $error] = Native::process([...$git, 'ls-tree', '--full-tree', '-rtz', $oid], $path, $env, capture: true);
        Native::require($exit === 0 && $error === '' && ($tree === '' || str_ends_with($tree, "\0")),
            'Published Codex tree cannot be verified');
        $entries = [];
        foreach (explode("\0", rtrim($tree, "\0")) as $row) {
            if ($row === '') {
                continue;
            }
            Native::require(preg_match('/\A([0-7]{6}) (?:tree|blob|commit) ([0-9a-f]+)\t(.+)\z/s', $row, $match) === 1
                && strlen($match[2]) === strlen($oid), 'Published Codex tree entry cannot be verified');
            $entries[$match[3]] = [$match[1], $match[2]];
        }
        $algorithm = strlen($oid) === 40 ? 'sha1' : 'sha256';
        // Walk actual entries: index flags cannot hide edits, ignored output, or other extra paths.
        SourceProtection::deliveryTree($path, $device, static function (string $entry, array $info) use ($path, &$entries, $algorithm): void {
            if ($entry === $path.'/.git') {
                return; // The surviving pointer was checked above.
            }
            $relative = substr($entry, strlen($path) + 1);
            [$expectedMode, $blob] = $entries[$relative] ?? ['', ''];
            unset($entries[$relative]);
            $kind = $info['mode'] & 0170000;
            $mode = match ($kind) {
                0040000 => '040000',
                0120000 => '120000',
                default => ($info['mode'] & 0100) === 0 ? '100644' : '100755',
            };
            $hold = 'Changed or unverifiable Codex source retained: '.$entry;
            Native::require($mode === $expectedMode, $hold);
            if ($kind === 0040000) {
                return;
            }
            if ($kind === 0120000) {
                $target = @readlink($entry);
                Native::require(is_string($target) && hash($algorithm, 'blob '.strlen($target)."\0".$target) === $blob, $hold);
                return;
            }
            $file = @fopen($entry, 'rb');
            Native::require(is_resource($file), $hold);
            try {
                $identity = array_intersect_key($info, array_flip(['ino', 'dev', 'mode', 'size', 'mtime', 'ctime']));
                $sameFile = static function () use ($file, $identity): bool {
                    $current = fstat($file);
                    return is_array($current) && array_intersect_key($current, $identity) === $identity;
                };
                $hash = hash_init($algorithm);
                hash_update($hash, 'blob '.$info['size']."\0");
                Native::require($sameFile() && hash_update_stream($hash, $file) === $info['size']
                    && hash_final($hash) === $blob && $sameFile(), $hold);
            } finally {
                fclose($file);
            }
        });
        Native::require($allowMissing || $entries === [], 'Published tracked entries are missing; Codex source retained');
        self::requireIdleGit($admin);
    }

    public static function finishQa(string $root, Checkout $checkout, Docker $docker, string $oid): int
    {
        $path = $checkout->path;
        $main = $checkout->main;
        Native::require(preg_match('/\A[0-9a-f]{40}(?:[0-9a-f]{24})?\z/D', $oid) === 1
            && preg_match('/\Aqa-(task-[0-9]{5})-'.preg_quote($oid, '/').'\z/D', basename($path), $parts) === 1
            && Checkout::sourceLayout($main, $path) !== null && Native::canonical($path) === $path,
            'Expected an exact qa-task-NNNNN-FULL_OID path under a supported owned source root and its full OID');
        foreach ([dirname($path, 2), dirname($path), $path] as $directory) {
            Checkout::canonicalDirectory($directory);
        }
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
        bool $codex = false, ?string $qaBranch = null, ?string $runner = null): int
    {
        $main = $checkout->main;
        $path = $checkout->path;
        $state = $checkout->state();
        $configRoot = self::checkFinishConfig($checkout);
        $locator = $checkout->locator();
        $parent = dirname($path);
        $entries = static fn (): array => Checkout::registrations($main, deliveryDetails: true);
        $entry = array_column($entries(), null, 'path')[$path] ?? null;
        $source = SourceProtection::deliveryRoot($path);
        $recovery = FinishRecovery::read($main, $path);
        $pair = getenv('FIGHT_TOOLING_PAIR');
        Native::require(is_string($pair) && preg_match('/\A[0-9a-f]{64}\z/D', $pair) === 1, 'Finish requires a verified managed tooling pair');
        if ($recovery !== null) {
            Native::require($recovery['pair'] === $pair && $recovery['oid'] === $oid && $recovery['project'] === $checkout->project
                && $recovery['state'] === $state && $recovery['pr'] === $pr && $recovery['outcome'] === $outcome
                && $recovery['mode'] === ($qaBranch === null ? 'delivery' : 'qa')
                && ($source === null || $recovery['source'] === $source),
                'Finish arguments, source identity or installed pair do not match the original recovery');
            Native::require($recovery['phase'] !== 'complete' || ($entry === null && $source === null && $configRoot === null),
                'The original retirement is complete; replacement paths or registrations will not be retired');
        }
        $operation = $qaBranch === null ? 'finish' : 'finish-qa';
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
            sort($qaVolumeNames);
            self::qaRuntime($checkout, $docker, $qaBranch, $qaAlternate, $qaVolumes, allowEmptyState: $entry === null && $source === null);
        }
        $absent = ['project' => $checkout->project, 'eligible_closeout' => true, 'source_absent' => true,
            'registration_absent' => true, 'runtime_absent' => true, 'config_absent' => true];
        if ($recovery === null && $entry === null && $source === null && ($configRoot === null || @scandir($state) === ['.', '..'])) {
            if ($qaBranch !== null) {
                Native::require(self::refOid($main, 'refs/heads/'.$qaBranch) === $oid
                    && !in_array($qaBranch, array_column($entries(), 'branch'), true), 'No exact surviving QA ref, or it is checked out elsewhere');
            }
            // Without a locator there is no authority to stop a runtime or delete a ref.
            $docker->requireRetired($qaVolumeNames);
            if ($configRoot !== null) {
                self::requireHostReaders($operation, retry: false);
                self::checkConfigConsumers($checkout, $operation, 'Runtime, source and registration absent; no source or Git changes in this attempt');
            }
            Native::require(!in_array($path, array_column($entries(), 'path'), true) && !Native::exists($path)
                && Native::canonical($path) === $path && self::checkFinishConfig($checkout) === $configRoot,
                'Source, registration or empty generated config changed: '.$state);
            if ($configRoot !== null) {
                // An interruption after unlinking the locator leaves only rmdir eligible.
                Native::require(@rmdir($state), 'Source and registration absent; cannot retire empty generated config: '.$state);
            }
            Native::require(!Native::exists($state), 'Generated config remains: '.$state);
            echo Native::json([...$absent, 'already_absent' => true, 'branch_outcome' => $qaBranch === null ? 'not_observed' : 'retained',
                ...($qaBranch === null ? [] : ['ref' => 'refs/heads/'.$qaBranch, 'retained_oid' => $oid])])."\n";
            return 0;
        }
        // Refuse before writing intent or changing Docker, source, Git or config; complete readback needs no host scan.
        if (($recovery['phase'] ?? null) !== 'complete') {
            self::requireHostReaders($operation, retry: $recovery !== null);
        }
        // The launcher already selected the saved exact pair on recovery. Older saved pairs keep strict admission.
        $confinedLinks = in_array('dependency-hard-links', Provider::CAPABILITIES, true);
        if ($source !== null && ($recovery === null || $confinedLinks)) {
            try {
                Provider::require(1, ['dependency-hard-links']);
            } catch (RuntimeException $error) {
                throw new RuntimeException($error->getMessage().'. For a new finish, select a verified compatible Agent OS pair; '
                    .'see docs/engineering/LOCAL_TOOLING.md.', previous: $error);
            }
        }
        $record = $checkout->locatorRecord();
        $started = $recovery !== null ? ($recovery['phase'] !== 'down' ? $recovery : null) : ($record['finish'] ?? null);
        $branch = $entry['branch'] ?? $recovery['branch'] ?? $record['branch'] ?? '';
        Native::require($recovery === null || $recovery['branch'] === $branch, 'Original local branch changed');
        Native::require($qaBranch === null ? str_starts_with($branch, $codex ? 'codex/' : 'feature/') : $branch === $qaBranch,
            'Exact eligible published branch or purpose-created QA ref required');
        $ref = 'refs/heads/'.$branch;
        Native::run(['git', 'check-ref-format', $ref], $main);
        $recheck = static function (bool $registered, bool $present, bool $refPresent) use (
            $entries, $main, $path, $branch, $ref, $oid, $checkout, &$configRoot, &$record
        ): void {
            Native::require(SourceProtection::deliveryRoot($checkout->state()) === $configRoot && $checkout->locatorRecord() === $record,
                'Original runtime directory or locator changed');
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
            Native::require(is_array($started) && ($started['oid'] ?? null) === $oid && ($record['branch'] ?? $recovery['branch'] ?? null) === $branch
                && ($record['project'] ?? $recovery['project'] ?? null) === $checkout->project
                && ($source === null || ($started['source'] ?? null) === $source)
                && ($started['pr'] ?? ($codex ? null : $pr)) === $pr
                && is_string($started['admin'] ?? null), 'Original finish identity does not match this path/ref/OID/PR');
            $admin = $started['admin'];
            if ($entry !== null) {
                Native::require(self::adminOwns($checkout, $admin), 'Missing original linked Git administration');
                if (Native::exists($path.'/.git')) {
                    Native::require(self::linkedAdmin($checkout) === $admin, 'Linked Git administration changed: '.$path.'/.git');
                }
            }
        }
        Native::require($recovery === null || ($recovery['admin'] === $admin && $recovery['ref'] === $ref),
            'Original linked Git administration or local ref changed');
        $targetEnv = $source !== null && !Native::exists($path.'/.git')
            ? array_replace(getenv(), ['GIT_DIR' => $admin, 'GIT_WORK_TREE' => $path]) : null;
        $checkTree = static function () use ($path, $source, $admin, $oid, $codex, $confinedLinks): void {
            $roots = !$codex && $confinedLinks ? self::disposableDependencyRoots($path, $admin, $oid) : [];
            SourceProtection::deliveryTree($path, $source['device'], dependencyRoots: $roots);
        };
        $verifyDelivery = static function (): void {};
        $evidence = null;
        if ($qaBranch === null) {
            $refStorage = Native::lines(Native::run(['git', 'rev-parse', '--path-format=absolute',
                '--git-path', $ref, '--git-path', 'logs/'.$ref, '--git-path', 'packed-refs', '--git-path', 'reftable'], $main, capture: true));
            Native::require(count($refStorage) === 4, 'Cannot locate local Git ref storage');
            $retirementTargets = [$path, $state, $admin, ...$refStorage];
            $evidence = self::survivingOutcome($outcome, $retirementTargets);
            $verifyDelivery = static fn () => self::published($main, $oid, $ref, $pr, $codex);
        } else {
            Native::require(Native::run(['git', 'for-each-ref', '--format=%(upstream)', '--', $ref], $main, capture: true) === '',
                'QA ref has an upstream; retain source and runtime');
            // Source and hook holds are checked after the independently admitted Docker teardown.
        }
        $mountRoot = Checkout::sourceLayout($main, $path) === 'sibling' ? dirname(Checkout::siblingRoot($main))
            : ($codex ? dirname($path, 2) : null);
        $verifyDelivery();
        $discard = $qaBranch !== null;
        $selectedVolumes = $discard ? $qaVolumes[$checkout->project] : [];
        if ($codex && $source !== null) {
            SourceProtection::deliveryMounts($path, $main, $mountRoot);
            self::requireCodexClean($checkout, $admin, $oid, $source['device'], allowMissing: $started !== null);
        }
        if ($recovery === null) {
            if ($started !== null) {
                // Legacy locators only recorded finish after Docker was retired.
                $docker->requireRetired($qaVolumeNames);
            }
            $recovery = ['schema' => 1, 'phase' => $started === null ? 'down' : 'source', 'pair' => $pair,
                'mode' => $discard ? 'qa' : 'delivery', 'path' => $path, 'main' => $main, 'branch' => $branch,
                'ref' => $ref, 'oid' => $oid, 'admin' => $admin, 'source' => $source ?? $started['source'],
                'project' => $checkout->project, 'state' => $state, 'config' => $configRoot, 'locator' => $record,
                'pr' => $pr, 'outcome' => $outcome, 'evidence' => $evidence, 'volumes' => $qaVolumeNames,
                'runtime' => $docker->retirementIdentity($discard, $selectedVolumes)];
            FinishRecovery::write($recovery);
        }
        $recordedVolumes = $recovery['volumes'];
        sort($recordedVolumes);
        Native::require($recovery['evidence'] === $evidence && $recordedVolumes === $qaVolumeNames
            && ($configRoot === null ? ($recovery['config'] === null || ($entry === null && $source === null && $started !== null))
                : $recovery['config'] === $configRoot)
            && ($recovery['locator'] === $record || ($record === null && $entry === null && $source === null && $started !== null)),
            'Required outcome, storage rules or generated config identity changed; original retirement held');
        if ($recovery['phase'] === 'down') {
            $recheck(true, true, true);
            Native::require(SourceProtection::deliveryRoot($path) === $source && self::linkedAdmin($checkout) === $admin
                && self::checkFinishConfig($checkout) === $configRoot && FinishRecovery::read($main, $path) === $recovery,
                'Original finish identity or recovery changed before shutdown');
            $docker->down($discard, $recovery['runtime'], $selectedVolumes);
        } else {
            // Once source removal is admitted, never stop a newly started runtime on retry.
            $docker->requireOriginalRuntime($recovery['runtime'], $discard, $selectedVolumes);
        }
        if ($source !== null) {
            SourceProtection::deliveryMounts($path, $main, $mountRoot);
            $checkTree();
        }
        if ($qaBranch !== null) {
            if ($runner !== $main) {
                self::hooks($main, $runner, false);
            }
            Ingress::requireRetiredBinding($checkout, $admin);
        }
        self::hooks($main, $source === null ? $main : $path, false, $targetEnv);
        Native::require(self::checkFinishConfig($checkout) === $configRoot, 'Generated config directory changed: '.$state);
        Native::require($configRoot === null || is_writable($state),
            'Selected Docker teardown completed; generated config is not writable. Source and Git registration retained: '.$state);
        $docker->requireRetired($qaVolumeNames);
        Provider::require(1, ['consumer-recheck', 'configured-mounts']);
        self::checkConfigConsumers($checkout, $operation, 'Runtime retired; no source or Git changes in this attempt', allowMissing: $configRoot === null);
        if ($qaBranch === null) {
            Native::require(self::survivingOutcome($outcome, $retirementTargets) === $evidence, 'Required outcome changed: '.$outcome);
        }
        if ($source !== null) {
            $verifyDelivery();
            $recheck(true, true, true);
            Native::require(self::adminOwns($checkout, $admin)
                && ((!$codex || $started !== null) && !Native::exists($path.'/.git') || self::linkedAdmin($checkout) === $admin),
                'Linked Git administration changed before source removal');
            SourceProtection::deliveryMounts($path, $main, $mountRoot);
            if ($codex && $started !== null) {
                self::requireCodexClean($checkout, $admin, $oid, $source['device'], allowMissing: true);
            }
            if ($qaBranch !== null) {
                self::qaSource($path, $targetEnv, $started !== null);
                Ingress::requireRetiredBinding($checkout, $admin);
                $docker->requireVolumesAbsent($qaVolumeNames);
            }
            $names = @scandir($parent, SCANDIR_SORT_NONE);
            Native::require(is_array($names) && in_array(basename($path), $names, true) && SourceProtection::deliveryRoot($path) === $source,
                'Source directory identity or exact spelling changed: '.$path);
            $docker->requireOriginalRuntime($recovery['runtime'], $discard, $selectedVolumes);
            $docker->requireRetired($qaVolumeNames);
            SourceProtection::checkConsumers($path, $main, $operation, alsoProtect: $configRoot === null ? [] : [$state]);
            $checkTree(); // Inventory again after the final configured-path and reader checks.
            $recheck(true, true, true);
            Native::require(SourceProtection::deliveryRoot($path) === $source && FinishRecovery::read($main, $path) === $recovery,
                'Source or retirement intent changed before native removal');
            if ($recovery['phase'] === 'down') {
                $recovery['phase'] = 'source';
                FinishRecovery::write($recovery);
            }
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
            $verifyDelivery();
            if ($qaBranch !== null) {
                Ingress::requireRetiredBinding($checkout, $admin);
            }
            $recheck(true, false, true);
            Native::require(self::adminOwns($checkout, $admin), 'Linked Git administration changed before registration removal');
            [$exit] = Native::process(['git', 'worktree', 'remove', '--', $path], $main, capture: true);
            Native::require($exit === 0, 'Source is absent; inspect exact Git registration, local ref and retained config (Git exit '.$exit.')');
        }
        if ($refPresent) {
            $verifyDelivery();
        }
        $recheck(false, false, $refPresent);
        if ($refPresent && $qaBranch === null) {
            [$exit] = Native::process(['git', 'update-ref', '--no-deref', '-d', $ref, $oid], $main, capture: true);
            Native::require($exit === 0, 'Source and registration are absent; compare-delete of '.$ref.' failed (Git exit '.$exit.'); config retained');
        }
        $verifyDelivery();
        $recheck(false, false, $qaBranch !== null);
        $docker->requireRetired($qaVolumeNames);
        Native::require(self::checkFinishConfig($checkout) === $configRoot,
            'Source and registration absent; generated config directory changed: '.$state);
        if ($configRoot !== null) {
            self::checkConfigConsumers($checkout, $operation, 'Runtime, source and registration absent');
        }
        $recheck(false, false, $qaBranch !== null);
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
        $alreadyAbsent = $recovery['phase'] === 'complete';
        if (!$alreadyAbsent) {
            $recovery['phase'] = 'complete';
            FinishRecovery::write($recovery);
        }
        echo Native::json([...$absent, 'ref' => $ref, 'already_absent' => $alreadyAbsent,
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
        Native::require(self::adminOwns($checkout, $admin)
            && $checkout->commonGit() === Native::run(['git', 'rev-parse', '--path-format=absolute', '--git-common-dir'], $checkout->main, capture: true),
            'Foreign or aliased linked Git administration: '.$admin);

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
        SourceProtection::deliveryMounts($state, $checkout->main, dirname(Checkout::siblingRoot($checkout->main)));
        foreach ([dirname($state, 2), dirname($state)] as $parent) {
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

    private static function qaRuntime(Checkout $checkout, Docker $docker, string $branch, string $alternate, array $volumeNames,
        bool $allowEmptyState = false): void
    {
        $state = $checkout->state();
        $locator = $checkout->locator();
        foreach (Checkout::runtimeRegistries($checkout->main) as $registry) {
            Native::require(!Native::exists($registry.'/'.$alternate), 'Alternate runtime state remains; retain it and ask the runtime owner');
        }
        // A separate cache can remain after the alternate runtime (and its locator) is gone.
        Checkout::hasLegacyCache($checkout->main, $alternate);
        $docker->requireProjectAbsent($alternate, $volumeNames[$alternate]);
        $docker->requireNoAlternateLocators();
        $owner = $checkout->path.'/var/local-runtime/project';
        if (Native::exists($owner)) {
            Native::require(is_file($owner) && Native::canonical($owner) === $owner && Native::read($owner) === $checkout->project."\n",
                'Checkout-local runtime state belongs to an unknown or different project');
        }
        if (!Native::exists($locator)) {
            Native::require((!Native::exists($state) || ($allowEmptyState && @scandir($state) === ['.', '..']))
                && !Native::exists(dirname($owner)) && !Native::exists($checkout->path.'/var/account'),
                'Unlocated QA runtime state; retain it for the runtime owner');
            $docker->requireProjectAbsent($checkout->project, $volumeNames[$checkout->project]);
            $docker->requireRetired();
            return;
        }
        $record = $checkout->locatorRecord();
        Native::require(($record['branch'] ?? null) === $branch
            && array_diff(array_keys($record), ['path', 'branch', 'project', 'state', 'main', 'runtime', 'identity', 'enrolled', 'finish']) === [],
            'QA locator does not identify the exact disposable branch or contains unknown state');
        $cleanup = $state.'/down.json';
        Native::require(!Native::exists($cleanup) || Native::read($cleanup) === Native::json(['services' => (object) [], 'name' => $checkout->project])."\n",
            'Unexpected contents in generated QA down configuration; retain it');
    }

    /** @return list<string> */
    private static function disposableDependencyRoots(string $path, string $admin, string $oid): array
    {
        $roots = array_fill_keys(self::DEPENDENCY_ROOTS, true);
        $git = ['git', '--no-optional-locks', '--no-replace-objects', '--git-dir='.$admin, '--work-tree='.$path];
        $env = array_replace(getenv(), ['GIT_INDEX_FILE' => $admin.'/index', 'GIT_NO_LAZY_FETCH' => '1']);
        foreach ([['ls-files', '--cached', '-z'], ['ls-tree', '-r', '--full-tree', '--name-only', '-z', $oid]] as $command) {
            [$exit, $out, $error] = Native::process([...$git, ...$command], $path, $env, capture: true);
            Native::require($exit === 0 && $error === '' && ($out === '' || str_ends_with($out, "\0")),
                'Cannot qualify disposable dependency output against the original commit and index');
            foreach (explode("\0", rtrim($out, "\0")) as $file) {
                $tracked = strtolower($file); // Conservatively exclude case aliases, also on case-insensitive hosts.
                foreach (array_keys($roots) as $root) {
                    if ($tracked !== '' && (Native::beneath($tracked, $root) || Native::beneath($root, $tracked))) {
                        unset($roots[$root]);
                    }
                }
            }
        }

        return array_map(static fn (string $root): string => $path.'/'.$root, array_keys($roots));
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
        if (!$retry) {
            Native::require($git(['ls-files', '--others', '--exclude-standard', '-z']) === '', 'Untracked QA output remains; retain source');
        }
        // Partial removal can delete .gitignore; validate every non-indexed path on an admitted retry.
        $output = $git(['ls-files', '--others', ...($retry ? [] : ['--ignored', '--exclude-standard']), '-z']);
        foreach (explode("\0", $output) as $file) {
            Native::require($file === '' || preg_match('~\A(?:vendor|client/node_modules|public/dist|var/(?:cache|log|reports/coverage)|\.phpunit\.cache)/~', $file) === 1
                || preg_match('~\A(?:\.env(?:\.local)?|config/reference\.php|var/account/(?:admin/mysql-root|mysql-app|(?:csrf|auth|access|delivery)\.key|verified-origin)|var/local-runtime/(?:project|edge\.conf|gateway\.conf|(?:redis|hub-publisher|hub-subscriber)\.key|tls/(?:leaf|key)\.pem|(?:Composer lock install|npm lock install)\.input))\z~D', $file) === 1,
                $retry ? 'Unknown QA output remains after partial removal; retain source and inspect remaining Git paths'
                    : 'Unknown ignored QA output remains; retain source and inspect ignored Git paths');
        }
    }

    private static function requireHostReaders(string $operation, bool $retry): void
    {
        try {
            Provider::require(1, ['host-readers']);
        } catch (RuntimeException $error) {
            $remedy = $retry
                ? 'Keep the saved intent and pair. Resume from a safe checkout of the original compatible caller revision '
                    .'with the original arguments and exact recorded provider and PHP CLI; restore the pair from its verified kit if missing.'
                : 'Select a verified Agent OS pair with API 1 host-readers for this new operation.';
            throw new RuntimeException($operation.' held: '.$error->getMessage().'. '.$remedy
                .' See docs/engineering/LOCAL_TOOLING.md.', previous: $error);
        }
    }

    private static function checkConfigConsumers(Checkout $checkout, string $operation, string $progress, bool $allowMissing = false): void
    {
        $state = $checkout->state();
        try {
            SourceProtection::checkConsumers($state, $checkout->main, $operation, allowMissing: $allowMissing, generatedConfig: true);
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
            foreach ([...Checkout::runtimeRegistries($main), Checkout::legacyCacheRoot($main)] as $registry) {
                $state = $registry.'/'.$project;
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
            $operation = 'remove-runtime-free-fixture';
            self::requireHostReaders($operation, retry: false);
            SourceProtection::check($path, $main, $operation);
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

    private static function originRepository(string $main): string
    {
        $origin = Native::run(['git', 'remote', 'get-url', 'origin'], $main, capture: true);
        Native::require(preg_match('~\A(?:git@github\.com:|https://github\.com/)([^/]+/[^/]+?)(?:\.git)?\z~D', $origin, $matches) === 1,
            'Supported exact GitHub origin required for publication proof');
        return $matches[1];
    }

    private static function published(string $main, string $oid, string $ref, string $pr, bool $codex): void
    {
        $repository = self::originRepository($main);
        Native::require(preg_match('~\Ahttps://github\.com/'.preg_quote($repository, '~').'/pull/[1-9][0-9]*\z~D', $pr) === 1,
            'Exact origin-owned PR required');
        $proof = Native::query(['gh', 'pr', 'view', $pr, '--json',
            'url,state,isDraft,headRefName,headRefOid,baseRefName,mergedAt,mergeCommit,isCrossRepository'], $main);
        Native::require($proof['url'] === $pr && $proof['headRefOid'] === $oid && $proof['headRefName'] === substr($ref, 11)
            && $proof['baseRefName'] === 'develop' && (!$codex || $proof['isCrossRepository'] === false),
            'Live PR repository/base/head identity mismatch');
        $remote = [];
        foreach (Native::lines(Native::run(['git', 'ls-remote', '--symref', 'origin', 'HEAD', 'refs/heads/develop', $ref],
            $main, capture: true)) as $line) {
            [$value, $name] = explode("\t", $line, 2);
            $remote[$name][] = $value;
        }
        $base = $remote['refs/heads/develop'][0] ?? '';
        Native::require(($remote['HEAD'] ?? []) === ['ref: refs/heads/develop', $base] && $base !== '',
            'Live origin default does not match develop');
        if ($codex || $proof['state'] === 'OPEN' || isset($remote[$ref])) {
            Native::require(($remote[$ref] ?? []) === [$oid], 'Published source unavailable or changed');
        }
        if ($proof['state'] === 'OPEN') {
            Native::require(!$proof['isDraft'], 'Draft evidence publication is not delivery completion');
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
