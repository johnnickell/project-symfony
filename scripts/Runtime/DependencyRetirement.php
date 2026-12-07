<?php

declare(strict_types=1);

namespace SymfonyStarter\Runtime;

use RuntimeException;

/** Qualifies and retires only the delivered checkout's two disposable dependency installs */
final class DependencyRetirement
{
    private const DIRECTORY = 0040000;
    private const ROOTS = ['client/node_modules', 'vendor'];

    public static function retire(Checkout $checkout, callable $recheck): void
    {
        $removed = [];
        try {
            clearstatcache(true);
            $device = @lstat(dirname($checkout->path));
            Native::require(is_array($device), 'Cannot identify dependency filesystem');
            $selection = self::selection($checkout->path, $device['dev'], self::ROOTS);
            if ($selection['entries'] === []) {
                return;
            }
            SourceProtection::checkDependencyEntries($checkout->main, array_keys($selection['ancestors'] + $selection['entries']));
            foreach (self::ROOTS as $relative) {
                $root = $checkout->path.'/'.$relative;
                if (!isset($selection['entries'][$root])) {
                    continue;
                }
                $expected = [
                    'ancestors' => array_filter($selection['ancestors'], static fn (string $path): bool => Native::beneath($root, $path), ARRAY_FILTER_USE_KEY),
                    'entries' => array_filter($selection['entries'], static fn (string $path): bool => Native::beneath($path, $root), ARRAY_FILTER_USE_KEY),
                ];
                $recheck();
                SourceProtection::checkConsumers($checkout->path, $checkout->main);
                $current = self::selection($checkout->path, $device['dev'], [$relative]);
                Native::require($current === $expected, 'Dependency selection changed: '.$relative);
                SourceProtection::checkDependencyEntries($checkout->main, array_keys($current['ancestors'] + $current['entries']));
                self::removeRoot($checkout->main, $root);
                $removed[] = $relative;
                echo 'Retired dependency install: '.$relative."\n";
            }
        } catch (RuntimeException $error) {
            throw new RuntimeException('Dependency retirement stopped; removed '.($removed === [] ? 'none' : implode(', ', $removed)).
                ': '.$error->getMessage(), previous: $error);
        }
    }

    private static function removeRoot(string $main, string $root): void
    {
        $sameDevice = PHP_OS_FAMILY === 'Darwin' ? '-x' : '--one-file-system';
        try {
            [$exit, , $error] = Native::process(['/bin/rm', '-rf', $sameDevice, '--', $root], $main, capture: true);
        } catch (RuntimeException $error) {
            throw new RuntimeException('Removal may be partial at '.$root.': '.$error->getMessage(), previous: $error);
        }
        Native::require($exit === 0 && $error === '' && !Native::exists($root),
            'Removal may be partial at '.$root.' (native exit '.$exit.'); inspect the exact root');
    }

    private static function selection(string $checkout, int $device, array $roots): array
    {
        SourceProtection::checkMounts($checkout);
        $ancestors = [$checkout => self::directory($checkout, $device)];
        $entries = [];
        $tracked = null;
        foreach ($roots as $relative) {
            $parent = dirname($checkout.'/'.$relative);
            $parents = [];
            if ($parent !== $checkout) {
                if (!Native::exists($parent)) {
                    continue;
                }
                $parents[$parent] = self::directory($parent, $device);
                self::checkGitBoundary($parent);
            }
            $root = $checkout.'/'.$relative;
            if (!Native::exists($root)) {
                continue;
            }
            self::directory($root, $device);
            $ancestors += $parents;
            $tracked ??= self::trackedPaths($checkout);
            self::checkTracked($checkout, $relative, $tracked);
            [$ignored] = Native::process(['git', 'check-ignore', '--quiet', '--', $relative.'/'], $checkout);
            Native::require($ignored === 0, 'Dependency root is not confirmed ignored: '.$relative);
            self::inventory($root, $device, $entries);
        }

        return ['ancestors' => $ancestors, 'entries' => $entries];
    }

    private static function trackedPaths(string $checkout): array
    {
        [$exit, $paths] = Native::process(['git', 'ls-files', '-z'], $checkout, capture: true);
        Native::require($exit === 0 && ($paths === '' || str_ends_with($paths, "\0")), 'Cannot inventory tracked Git paths');

        return $paths === '' ? [] : explode("\0", substr($paths, 0, -1));
    }

    private static function checkTracked(string $checkout, string $relative, array $tracked): void
    {
        $parts = explode('/', $relative);
        $depth = count($parts);
        $matches = [];
        foreach ($tracked as $name) {
            $indexed = explode('/', $name, $depth + 1);
            if (count($indexed) < $depth) {
                continue;
            }
            $parent = $checkout;
            foreach ($parts as $index => $part) {
                $path = $parent.'/'.$part;
                if ($part !== $indexed[$index]) {
                    // The same entry may have a different spelling in Git on this filesystem.
                    $alias = $parent.'/'.$indexed[$index];
                    $matches[$alias] ??= self::sameEntry($path, $alias);
                    if (!$matches[$alias]) {
                        continue 2;
                    }
                }
                $parent = $path;
            }
            throw new RuntimeException('Dependency root contains tracked files: '.$relative);
        }
    }

    private static function sameEntry(string $path, string $alias): bool
    {
        clearstatcache(true);
        $named = @lstat($alias);
        if ($named === false) {
            return false;
        }
        $selected = @lstat($path);
        Native::require(is_array($selected), 'Cannot identify dependency entry: '.$path);

        return $named['dev'] === $selected['dev'] && $named['ino'] === $selected['ino'];
    }

    private static function inventory(string $path, int $device, array &$entries): void
    {
        $entry = self::entry($path, $device);
        $entries[$path] = $entry;
        if (!str_starts_with($entry, self::DIRECTORY.':')) {
            return;
        }
        Native::require(realpath($path) === $path, 'Dependency directory is aliased: '.$path);
        $names = @scandir($path);
        Native::require(is_array($names), 'Cannot inspect dependency directory: '.$path);
        self::checkGitBoundary($path);
        foreach ($names as $name) {
            if ($name !== '.' && $name !== '..') {
                self::inventory($path.'/'.$name, $device, $entries);
            }
        }
    }

    private static function checkGitBoundary(string $path): void
    {
        Native::require(@lstat($path.'/.git') === false, 'Nested Git metadata retained: '.$path);
    }

    private static function directory(string $path, int $device): string
    {
        $entry = self::entry($path, $device);
        Native::require(str_starts_with($entry, self::DIRECTORY.':') && realpath($path) === $path,
            'Dependency path is aliased or not a directory: '.$path);
        $names = @scandir(dirname($path), SCANDIR_SORT_NONE);
        Native::require(is_array($names) && in_array(basename($path), $names, true),
            'Cannot confirm exact dependency path spelling: '.$path);

        return $entry;
    }

    private static function entry(string $path, int $device): string
    {
        clearstatcache(true);
        $info = @lstat($path);
        Native::require(is_array($info) && $info['uid'] === posix_getuid() && $info['dev'] === $device
            && realpath(dirname($path)) === dirname($path),
            'Dependency entry changed or has an alias, foreign owner or filesystem: '.$path);
        $kind = $info['mode'] & 0170000;
        $identity = $kind.':'.$info['ino'].':'.$info['mode'];
        if ($kind === self::DIRECTORY) {
            // Our own removals change directory timestamps and link counts.
            return $identity;
        }
        Native::require(in_array($kind, [0100000, 0120000], true) && $info['nlink'] === 1,
            'Special or hard-linked dependency entry retained: '.$path);

        return $identity.':'.$info['mtime'].':'.$info['ctime'].':'.$info['size'];
    }
}
