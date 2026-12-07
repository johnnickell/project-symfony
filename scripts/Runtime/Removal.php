<?php

declare(strict_types=1);

namespace SymfonyStarter\Runtime;

use FilesystemIterator;

/** Runs the existing guarded Worktrunk removal after Docker teardown */
final class Removal
{
    private const DOWN_HOOK = '{{ primary_worktree_path }}/bin/down --worktree {{ worktree_path }}';

    public static function finish(string $root, Checkout $checkout, Docker $docker, string $oid, string $outcome, string $pr): int
    {
        $delivery = static function (?string $ref) use ($checkout, $docker, $oid, $outcome, $pr): void {
            $docker->requireRetired();
            $path = realpath($outcome);
            Native::require($path !== false && is_file($path) && !Native::beneath($path, $checkout->path),
                'Record final outcomes outside disposable source first');
            self::published($checkout->main, $oid, $ref, $pr);
        };
        $teardown = static fn () => Native::run([$checkout->main.'/bin/down', '--worktree', $checkout->path], $checkout->main);

        return self::remove($root, $checkout, $oid, $teardown, $delivery);
    }

    public static function fixture(string $root, string $selector, string $oid): int
    {
        $checkout = Checkout::select($root, $selector, removed: true);
        $teardown = static function () use ($checkout): void {
            $main = $checkout->main;
            $project = Checkout::identity($checkout->path);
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

        return self::remove($root, $checkout, $oid, $teardown, null);
    }

    private static function hooks(string $main, string $path, bool $fixture): void
    {
        foreach (array_unique([$main, $path]) as $directory) {
            foreach (['pre-remove', 'post-remove'] as $phase) {
                $inventory = Native::run(['wt', 'hook', 'show', $phase, '--format=json'], $directory, capture: true);
                Native::require(str_starts_with($inventory, '['), 'Worktrunk hook inventory unavailable');
                $hooks = Native::decode($inventory);
                foreach ($hooks as $hook) {
                    Native::require(!$fixture && $phase === 'pre-remove' && ($hook['type'] ?? null) === $phase
                        && ($hook['source'] ?? null) === 'project' && ($hook['name'] ?? null) === 'runtime'
                        && ($hook['template'] ?? null) === self::DOWN_HOOK,
                        'Unqualified Worktrunk '.$phase.' hook in '.($directory === $main ? 'canonical' : 'target').
                        ' context; source retained, '.($fixture ? 'runtime absence qualified' : 'Docker teardown completed'));
                }
            }
        }
    }

    private static function remove(string $root, Checkout $checkout, string $oid, callable $teardown, ?callable $delivery): int
    {
        $path = $checkout->path;
        $main = $checkout->main;
        $project = $delivery === null ? Checkout::identity($path) : $checkout->project;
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
        Native::require($delivery !== null || !str_starts_with($branch, 'qa/'), 'Runtime-free fixture mode cannot remove a QA-purpose ref');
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
        $checkSource = static function () use ($main, $path, $branch, $ref, $refOid, $present, $entry, $oid, $delivery): void {
            $entries = array_column(Checkout::registrations($main), null, 'path');
            if ($present) {
                Native::require(($entries[$path] ?? null) === $entry, 'Source registration changed before removal');
                Native::require(Native::run(['git', 'rev-parse', 'HEAD'], $path, capture: true) === $oid,
                    'Source OID changed; unique work retained');
                Native::require(Native::run(['git', 'status', '--porcelain', '--untracked-files=all'], $path, capture: true) === '',
                    'Dirty/unique source retained');
                if ($delivery === null) {
                    Native::require(Native::run(['git', 'ls-files', '--others', '--ignored', '--exclude-standard'], $path, capture: true) === '',
                        'Ignored/private output remains; dispose only known temporary output after consumers end');
                }
            } else {
                Native::require(!Native::exists($path) && !isset($entries[$path]), 'Absent source path/registration changed before removal');
                Native::require(!in_array($branch, array_column($entries, 'branch'), true),
                    'Surviving ref is checked out in a registered worktree; source/ref retained');
            }
            if ($ref !== null) {
                Native::require($refOid() === $oid, 'Exact source ref/OID changed; unique work retained');
            }
            if ($delivery === null) {
                Native::run(['git', 'merge-base', '--is-ancestor', $oid, 'HEAD'], $main);
            }
        };
        $checkSource();
        if ($delivery !== null) {
            $delivery($ref);
        }
        $help = Native::run(['wt', 'remove', '--help'], $main, capture: true);
        foreach (['--yes', '--foreground', '--format'] as $option) {
            Native::require(str_contains($help, $option), 'Installed Worktrunk lacks qualified noninteractive removal support');
        }
        if ($present && $delivery !== null && str_starts_with($branch, 'feature/')) {
            require_once __DIR__.'/DependencyRetirement.php';
            $recheck = static function () use ($main, $path, $ref, $checkSource, $delivery): void {
                $checkSource();
                self::hooks($main, $path, false);
                $delivery($ref);
            };
            $recheck();
            DependencyRetirement::retire($checkout, $recheck);
        }
        if ($present) {
            SourceProtection::check($path, $main);
        }
        $checkSource();
        self::hooks($main, $present ? $path : $main, $delivery === null);
        if ($delivery === null) {
            $teardown();
        } else {
            $delivery($ref);
        }
        $checkSource();
        $target = $present ? $path : $branch;
        Native::require($target !== '', 'No exact native removal target');
        // The exact published ref is the only exception to the ordinary merged-ref policy.
        [$exit, $out] = Native::process(['wt', 'remove', ...($delivery === null ? [] : ['--force-delete']),
            '--foreground', '--format=json', '--yes', '--', $target], $main, capture: true, timeout: 120, noInput: true);
        Native::require($exit === 0, 'Worktrunk removal failed; inspect partial effects without force');
        $results = Native::decode($out);
        Native::require(array_is_list($results) && count($results) === 1 && is_array($results[0]),
            'Unknown Worktrunk removal result; inspect partial effects');
        $actual = $results[0];
        Native::require(($actual['kind'] ?? null) === ($present ? 'worktree' : 'branch_only') && ($actual['branch'] ?? null) === $branch
            && array_key_exists('branch_checked_out_at', $actual) && $actual['branch_checked_out_at'] === null
            && ($present ? ($actual['path'] ?? null) === $path : array_key_exists('detached_worktree', $actual)
                && $actual['detached_worktree'] === null && is_bool($actual['pruned'] ?? null))
            && in_array($actual['branch_outcome'] ?? null, $delivery === null ? ['deleted', 'retained_unmerged'] : ['deleted'], true),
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
        if ($proof['state'] === 'OPEN') {
            Native::require(!$proof['isDraft'], 'Draft evidence publication is not delivery completion');
            $remote = Native::run(['git', 'ls-remote', '--exit-code', 'origin', $ref], $main, capture: true);
            Native::require(preg_split('/\s+/', $remote) === [$oid, $ref], 'Published source unavailable or changed');
        } else {
            Native::require($proof['state'] === 'MERGED' && !empty($proof['mergedAt']) && !empty($proof['mergeCommit']['oid']),
                'PR not delivered; preserve local source');
            Native::run(['git', 'merge-base', '--is-ancestor', $proof['mergeCommit']['oid'], 'refs/remotes/origin/develop'], $main);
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
