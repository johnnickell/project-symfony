<?php

declare(strict_types=1);

namespace SymfonyStarter\Runtime;

use Fight\Tooling\MountGuard;
use Fight\Tooling\Provider;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/** Preserves the native consumer and filesystem holds used by guarded removal */
final class SourceProtection
{
    /** @param list<string> $alsoProtect Generated config directories rechecked in the same inventory. */
    public static function checkConsumers(
        string $checkout,
        string $main,
        string $operation,
        bool $allowMissing = false,
        array $alsoProtect = [],
        bool $generatedConfig = false,
    ): void {
        if ($allowMissing && !Native::exists($checkout)) {
            return; // Missing settings are never created by finish.
        }
        Provider::require(1, ['host-readers']);
        $directories = [$checkout, ...$alsoProtect];
        MountGuard::check($main, $directories, static function () use ($directories, $main, $operation, $generatedConfig): void {
            foreach ($directories as $index => $path) {
                $class = $generatedConfig || $index !== 0 ? 'generated-config' : 'source';
                MountGuard::requireIdleHost($main, $path, $operation, $class);
            }
        });
    }

    public static function checkMounts(string $checkout): void
    {
        if (PHP_OS_FAMILY === 'Linux') {
            foreach (Native::lines(trim(Native::read('/proc/self/mountinfo'))) as $line) {
                $mount = preg_replace_callback('/\\\\([0-7]{3})/', static fn (array $m): string => chr(octdec($m[1])), explode(' ', $line)[4]);
                Native::require(!Native::beneath($mount, $checkout), 'Nested mount retained');
            }
        }
    }

    public static function deliveryMounts(string $path, string $main, ?string $externalRoot = null): void
    {
        $overlaps = static fn (string $mount): bool => Native::beneath($mount, $path)
            || ($mount !== $main && Native::beneath($mount, $main) && Native::beneath($path, $mount))
            || ($externalRoot !== null && Native::beneath($mount, $externalRoot) && Native::beneath($path, $mount));
        if (PHP_OS_FAMILY === 'Linux') {
            $lines = Native::lines(trim(Native::read('/proc/self/mountinfo')));
            Native::require($lines !== [], 'Mount inventory unavailable: '.$path);
            foreach ($lines as $line) {
                $field = explode(' ', $line)[4] ?? '';
                Native::require(str_starts_with($field, '/'), 'Unqualified mount inventory: '.$path);
                $mount = preg_replace_callback('/\\\\([0-7]{3})/', static fn (array $m): string => chr(octdec($m[1])), $field);
                Native::require(!$overlaps($mount), 'Mounted path retained: '.$mount);
            }
            return;
        }
        Native::require(PHP_OS_FAMILY === 'Darwin', 'Unqualified native removal platform');
        [$exit, $out, $error] = Native::process(['/sbin/mount'], $main, capture: true);
        Native::require($exit === 0 && $error === '' && $out !== '', 'Mount inventory unavailable: '.$path);
        foreach (Native::lines(rtrim($out, "\n")) as $line) {
            Native::require(substr_count($line, ' on /') === 1 && preg_match('~ on (/.*) \\([^()]*\\)$~D', $line, $m) === 1,
                'Unqualified mount inventory: '.$path);
            // A Darwin Data-volume mount may be reported with or without the firmlink prefix.
            $mount = $m[1];
            $data = '/System/Volumes/Data';
            $logical = str_starts_with($mount, $data.'/') ? substr($mount, strlen($data)) : $mount;
            Native::require(!$overlaps($logical) && !$overlaps(Native::canonical($logical)), 'Mounted path retained: '.$mount);
        }
    }

    /** Returns the physical root identity; a retry must not erase a replacement directory. */
    public static function deliveryRoot(string $path): ?array
    {
        clearstatcache(true);
        if (!Native::exists($path)) {
            return null;
        }
        $parent = @lstat(dirname($path));
        $info = @lstat($path);
        Native::require(is_array($parent) && is_array($info) && ($info['mode'] & 0170000) === 0040000
            && $info['dev'] === $parent['dev'] && $info['uid'] === posix_getuid(), 'Unqualified source directory: '.$path);

        return ['device' => $info['dev'], 'inode' => $info['ino']];
    }

    /** @param list<string> $dependencyRoots Exact, eligible install directories within this source. */
    public static function deliveryTree(string $path, int $device, ?callable $inspect = null, array $dependencyRoots = []): void
    {
        clearstatcache(true);
        $files = array_fill_keys($dependencyRoots, []);
        $walk = static function (string $directory, ?string $dependencyRoot = null) use (&$walk, &$files, $path, $device, $inspect): void {
            $names = @scandir($directory, SCANDIR_SORT_NONE);
            Native::require(is_array($names), 'Cannot inspect source directory: '.$directory);
            // Detect linked/ordinary nested checkouts and bare Git administration without opening file contents.
            if ($directory !== $path) {
                Native::require(!Native::exists($directory.'/.git') && !(is_file($directory.'/HEAD')
                    && (is_dir($directory.'/objects') || Native::exists($directory.'/commondir'))),
                    'Nested Git work retained: '.$directory);
            }
            foreach ($names as $name) {
                if ($name === '.' || $name === '..') {
                    continue;
                }
                $entry = $directory.'/'.$name;
                $info = @lstat($entry);
                Native::require(is_array($info) && $info['dev'] === $device && $info['uid'] === posix_getuid(),
                    'Source entry changed or has a foreign owner or filesystem: '.$entry);
                $kind = $info['mode'] & 0170000;
                if ($kind === 0100000 && $dependencyRoot !== null) {
                    $files[$dependencyRoot][$entry] = ['dev' => $info['dev'], 'ino' => $info['ino'], 'nlink' => $info['nlink']];
                } elseif ($kind !== 0040000) {
                    Native::require(in_array($kind, [0100000, 0120000], true) && $info['nlink'] === 1,
                        'Special or hard-linked source entry retained: '.$entry);
                }
                if ($inspect !== null) {
                    $inspect($entry, $info);
                }
                if ($kind === 0040000) {
                    $walk($entry, isset($files[$entry]) ? $entry : $dependencyRoot);
                }
            }
        };
        $walk($path);
        foreach ($files as $install) {
            Provider::requireConfinedHardLinks($install);
        }
    }

    public static function check(string $checkout, string $main, string $operation): void
    {
        self::checkConsumers($checkout, $main, $operation);
        $device = stat(dirname($checkout))['dev'];
        self::checkMounts($checkout);
        $tree = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($checkout, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
        $check = static function (string $path) use ($checkout, $main, $device): void {
            if ($path !== $checkout && is_dir($path) && !is_link($path)) {
                Native::require(!Native::exists($path.'/.git'), 'Nested Git checkout retained');
            }
            $info = lstat($path);
            Native::require($info !== false && $info['dev'] === $device, 'Nested filesystem retained');
            Native::require($info['uid'] === posix_getuid(), 'Source filesystem protection/foreign owner');
            Native::require(($info['mode'] & 0170000) !== 0140000, 'Source socket remains');
            if (PHP_OS_FAMILY === 'Darwin') {
                $mode = Native::run(['/usr/bin/stat', '-f', '%f', $path], $main, capture: true);
                Native::require($mode === '0', 'Source filesystem protection/foreign owner');
                Native::require(count(Native::lines(Native::run(['ls', '-lde', $path], $main, capture: true))) === 1,
                    'Source ACL protection; no automatic stripping');
            }
        };
        $check($checkout);
        foreach ($tree as $file) {
            $check($file->getPathname());
        }
    }
}
