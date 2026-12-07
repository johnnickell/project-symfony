<?php

declare(strict_types=1);

namespace SymfonyStarter\Runtime;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/** Preserves the native consumer and filesystem holds used by guarded removal */
final class SourceProtection
{
    private static function parentMountUnused(array $container, array $mount, string $checkout, string $source, string $main): void
    {
        $target = rtrim($mount['Destination'], '/').'/'.ltrim(substr($checkout, strlen($source)), '/');
        Native::require($container['State']['Running'], 'Parent source mount requires live consumer qualification');
        $configured = array_intersect_key($container['Config'], array_flip(['WorkingDir', 'Entrypoint', 'Cmd']));
        Native::require(!str_contains(Native::json($configured), $target), 'Container configuration consumes candidate source');
        // Inspect as the configured identity. Return only status; never export process contents.
        $script = <<<'SH'
for process in /proc/[0-9]*; do
    [ "$process" = "/proc/$$" ] && continue
    [ -d "$process" ] || continue
    [ -r "$process/cmdline" ] && [ -r "$process/maps" ] && [ -r "$process/fd" ] || exit 2
    grep -F -q -- "$1" "$process/cmdline" "$process/maps"
    status=$?
    [ "$status" -eq 0 ] && exit 3
    [ "$status" -eq 1 ] || exit 2
    for descriptor in "$process/cwd" "$process/exe" "$process"/fd/*; do
        [ -L "$descriptor" ] || continue
        value=$(readlink "$descriptor") || { [ ! -L "$descriptor" ] && continue; exit 2; }
        case "$value" in "$1"|"$1"/*) exit 3 ;; esac
    done
done
SH;
        [$exit] = Native::process(['docker', 'exec', $container['Id'], 'sh', '-c', $script, 'source-consumer-check', $target],
            $main, capture: true, timeout: 60);
        $id = substr($container['Id'], 0, 12);
        Native::require($exit !== 3, 'Parent-mounted container consumes candidate source: '.$id);
        Native::require($exit === 0, 'Parent-mounted container process visibility unavailable with configured identity: '.$id);
    }

    private static function readonlyDockerHandles(string $output, string $main): void
    {
        $records = [];
        $process = [];
        $last = null;
        foreach (Native::lines($output) as $line) {
            $key = substr($line, 0, 1);
            $value = substr($line, 1);
            if ($key === 'p') {
                $process = ['pid' => $value];
                $last = null;
            } elseif ($key === 'u') {
                $process['uid'] = $value;
            } elseif ($key === 'f') {
                $last = count($records);
                $records[] = ['process' => $process, 'fd' => $value];
            } elseif ($last !== null && in_array($key, ['a', 't'], true)) {
                $records[$last][$key] = $value;
            }
        }
        Native::require($records !== [], 'Source consumer visibility unavailable');
        $qualified = [];
        foreach ($records as $record) {
            $process = $record['process'];
            Native::require(($record['a'] ?? null) === 'r' && in_array($record['t'] ?? null, ['REG', 'DIR'], true)
                && preg_match('/\A\*?[0-9]+\z/D', $record['fd']) === 1 && ($process['uid'] ?? null) === (string) posix_getuid(),
                'Source has active/unknown cwd, writer or reader; retain source');
            $pid = $process['pid'];
            if (!isset($qualified[$pid])) {
                $executable = Native::run(['ps', '-p', $pid, '-o', 'comm='], $main, capture: true);
                Native::require($executable === '/System/Library/Frameworks/Virtualization.framework/Versions/A/'
                    .'XPCServices/com.apple.Virtualization.VirtualMachine.xpc/Contents/MacOS/com.apple.Virtualization.VirtualMachine',
                    'Source reader is not qualified Docker file sharing');
                $handles = Native::lines(Native::run(['lsof', '-nP', '-p', $pid, '-Fn'], $main, capture: true));
                $disk = (getenv('HOME') ?: posix_getpwuid(posix_getuid())['dir']).'/Library/Containers/com.docker.docker/Data/vms/0/data/Docker.raw';
                Native::require(is_file($disk) && in_array('n'.$disk, $handles, true),
                    'Virtualization reader lacks actual Docker runtime backing evidence');
                $qualified[$pid] = true;
            }
        }
    }

    public static function checkConsumers(string $checkout, string $main): void
    {
        $ids = Native::lines(Native::run(['docker', 'ps', '-aq'], $main, capture: true));
        foreach ($ids === [] ? [] : Native::query(['docker', 'inspect', ...$ids], $main) as $container) {
            foreach ($container['Mounts'] as $mount) {
                if ($mount['Type'] !== 'bind') {
                    continue;
                }
                $source = Native::canonical($mount['Source']);
                Native::require(!Native::beneath($source, $checkout), 'Source bind dependency remains; qualify the actual consumer before source removal');
                if (Native::beneath($checkout, $source)) {
                    self::parentMountUnused($container, $mount, $checkout, $source, $main);
                }
            }
        }
        [$exit, $out, $error] = Native::process(['lsof', '-nP', '-Fpuaftn', '+D', $checkout], $main, capture: true, timeout: 60);
        Native::require(in_array($exit, [0, 1], true) && trim($error) === '', 'Source consumer visibility unavailable');
        if (trim($out) !== '') {
            self::readonlyDockerHandles(trim($out), $main);
        }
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

    public static function checkDependencyEntries(string $main, array $paths): void
    {
        if (PHP_OS_FAMILY !== 'Darwin') {
            return;
        }
        // Keep arguments below the native limit for ordinary install paths.
        foreach (array_chunk($paths, 64) as $batch) {
            if (!self::plainDarwinEntries($main, $batch)) {
                foreach ($batch as $path) {
                    Native::require(self::plainDarwinEntries($main, [$path]),
                        'Dependency filesystem protection or native inspection failure: '.$path);
                }
            }
        }
    }

    private static function plainDarwinEntries(string $main, array $paths): bool
    {
        [$exit, $flags, $error] = Native::process(['/usr/bin/stat', '-f', '%f', ...$paths], $main, capture: true);
        if ($exit !== 0 || $error !== '' || $flags !== str_repeat("0\n", count($paths))) {
            return false;
        }
        [$exit, $listing, $error] = Native::process(['/bin/ls', '-blden', ...$paths], $main, capture: true);
        if ($exit !== 0 || $error !== '' || !str_ends_with($listing, "\n")) {
            return false;
        }
        // Escaped pathnames cannot masquerade as extra records; any ACL adds a marker or a record.
        $lines = Native::lines(substr($listing, 0, -1));
        return count($lines) === count($paths)
            && array_all($lines, static fn (string $line): bool => preg_match('/^[dl-][rwxstST-]{9}@?\s/', $line) === 1);
    }

    public static function check(string $checkout, string $main): void
    {
        self::checkConsumers($checkout, $main);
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
