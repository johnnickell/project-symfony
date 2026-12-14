<?php

declare(strict_types=1);

namespace SymfonyStarter\Runtime;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/** Preserves the native consumer and filesystem holds used by guarded removal */
final class SourceProtection
{
    private static function parentMountUnused(array $container, array $mount, string $checkout, string $relative, string $main, bool $resolveReferences): void
    {
        Native::require($container['State']['Running'], 'Parent source mount requires live consumer qualification');
        if ($resolveReferences) {
            self::checkParentReferences($container, $mount['Destination'], $relative, $main, $checkout);
            return;
        }
        $target = rtrim($mount['Destination'], '/').'/'.$relative;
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

    private static function checkParentReferences(array $container, string $destination, string $relative, string $main, string $path): void
    {
        // Walk each path argument inside the container, without executing shell text or exporting process data.
        $checkArgs = <<<'SH'
target=$1
base=$2
shift 2
for arg do
    # Preserve observable absolute literals in command text without evaluating that text.
    case " $arg " in
        *[[:space:]\"\'=\(]"$target"/*|*[[:space:]\"\'=\(]"$target"[[:space:]\"\'\;\)\|\&\>\<]*) exit 255 ;;
    esac
    case "$arg" in
        -*=*) arg=${arg#*=} ;;
        -*|'') continue ;;
    esac
    case "$arg" in /*) rest=$arg ;; *) rest=$base/$arg ;; esac
    path=
    links=0
    while [ -n "$rest" ]; do
        part=${rest%%/*}
        case "$rest" in */*) rest=${rest#*/} ;; *) rest= ;; esac
        case "$part" in
            ''|.) continue ;;
            ..) path=${path%/*}; continue ;;
        esac
        next=$path/$part
        [ "$next" != "$target" ] || exit 255
        if [ -L "$next" ]; then
            links=$((links + 1))
            [ "$links" -le 40 ] || exit 2
            link=$(readlink -- "$next") || exit 2
            case "$link" in /*) path= ;; esac
            rest=$link/$rest
        else
            path=$next
            if [ -d "$path" ]; then
                [ -x "$path" ] || exit 2
            elif [ -e "$path" ] && [ -n "$rest" ]; then
                break # Missing components may be created by the pending config write.
            fi
        fi
    done
done
SH;
        $inspect = <<<'SH'
checker=$1
parent=$(readlink -f -- "$2") && [ -d "$parent" ] || exit 2
target=${parent%/}/$3
workdir=$4
shift 4
sh -c "$checker" reference-check "$target" / "$workdir" || exit "$?"
sh -c "$checker" reference-check "$target" "$workdir" "$@" || exit "$?"
namespace=$(readlink /proc/self/ns/mnt) || exit 2
uses_target() {
    case "$1" in "$target"|"$target"/*|"$target (deleted)") exit 255 ;; esac
}
for process in /proc/[0-9]*; do
    [ "$process" = "/proc/$$" ] && continue
    [ -d "$process" ] || continue
    [ -r "$process/cmdline" ] && [ -r "$process/maps" ] && [ -r "$process/fd" ] || exit 2
    [ / -ef "$process/root" ] && [ "$(readlink "$process/ns/mnt")" = "$namespace" ] || exit 2
    cwd=$(readlink "$process/cwd") || exit 2
    uses_target "$cwd"
    case "$cwd" in /*) ;; *) exit 2 ;; esac
    xargs -0 sh -c "$checker" reference-check "$target" "$cwd" < "$process/cmdline"
    case "$?" in 0) ;; 124) exit 255 ;; *) exit 2 ;; esac
    while IFS=' ' read -r address perms offset device inode mapped; do
        uses_target "$mapped"
    done < "$process/maps" || exit 2
    for descriptor in "$process/exe" "$process"/fd/*; do
        [ -L "$descriptor" ] || continue
        value=$(readlink "$descriptor") || { [ ! -L "$descriptor" ] && continue; exit 2; }
        uses_target "$value"
    done
done
SH;
        $config = $container['Config'];
        [$exit] = Native::process(['docker', 'exec', $container['Id'], 'sh', '-c', $inspect, 'parent-consumer-check',
            $checkArgs, $destination, $relative, $config['WorkingDir'] ?: '/', ...($config['Entrypoint'] ?? []), ...($config['Cmd'] ?? [])],
            $main, capture: true, timeout: 60);
        $id = substr($container['Id'], 0, 12);
        Native::require($exit !== 255, 'Parent-mounted container consumes '.$path.': '.$id);
        Native::require($exit === 0, 'Parent-mounted container references to '.$path.' cannot be qualified: '.$id);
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

    /** Relative suffix below an exact or physically equivalent mount, including case aliases. */
    private static function relativeTo(string $path, string $parent): ?string
    {
        if (Native::beneath($path, $parent)) {
            return ltrim(substr($path, strlen($parent)), '/');
        }
        $root = @stat($parent);
        if ($root === false) {
            return null;
        }
        for ($ancestor = $path; $ancestor !== '/'; $ancestor = dirname($ancestor)) {
            $info = @stat($ancestor);
            if ($info !== false && $info['dev'] === $root['dev'] && $info['ino'] === $root['ino']) {
                return ltrim(substr($path, strlen($ancestor)), '/');
            }
        }

        return null;
    }

    /** @param list<string> $retiring Exact Docker IDs already qualified for the imminent teardown */
    public static function checkConsumers(string $checkout, string $main, array $retiring = [], bool $allowMissing = false, bool $resolveParentReferences = false): void
    {
        $ids = Native::lines(Native::run(['docker', 'ps', '-aq'], $main, capture: true));
        $containers = array_filter($ids === [] ? [] : Native::query(['docker', 'inspect', ...$ids], $main),
            static fn (array $container): bool => !in_array($container['Id'], $retiring, true));
        $volumeNames = [];
        foreach ($containers as $container) {
            foreach ($container['Mounts'] ?? [] as $mount) {
                if (($mount['Type'] ?? null) === 'volume') {
                    $name = $mount['Name'] ?? '';
                    Native::require($name !== '' && !str_starts_with($name, '-'), 'Container volume inventory unavailable');
                    $volumeNames[$name] = true;
                }
            }
        }
        $volumes = $volumeNames === [] ? [] : array_column(
            Native::query(['docker', 'volume', 'inspect', ...array_keys($volumeNames)], $main), null, 'Name');
        foreach ($containers as $container) {
            $mounts = $container['Mounts'] ?? null;
            Native::require(is_array($mounts), 'Container mount inventory unavailable');
            $parents = [];
            foreach ($mounts as $mount) {
                $type = $mount['Type'] ?? null;
                if ($type === 'tmpfs') {
                    continue;
                }
                $hostPath = $mount['Source'] ?? '';
                if ($type === 'volume') {
                    $volume = $volumes[$mount['Name']] ?? [];
                    $options = $volume['Options'] ?? [];
                    Native::require(($volume['Driver'] ?? null) === 'local' && ($options === [] ||
                        (in_array($options['type'] ?? '', ['none', 'bind'], true)
                            && str_starts_with($options['device'] ?? '', '/'))), 'Unqualified container volume; retain source and runtime');
                    $hostPath = $options['device'] ?? $hostPath;
                }
                Native::require(in_array($type, ['bind', 'volume'], true) && str_starts_with($mount['Destination'] ?? '', '/')
                    && str_starts_with($hostPath, '/'), 'Unqualified container mount; retain source and runtime');
                $source = Native::canonical($hostPath);
                Native::require(self::relativeTo($source, $checkout) === null,
                    'Source bind dependency remains; qualify the actual consumer before source removal');
                $relative = self::relativeTo($checkout, $source);
                if ($relative !== null) {
                    $parents[] = [$mount, $relative];
                }
            }
            foreach ($parents as [$mount, $relative]) {
                self::parentMountUnused($container, $mount, $checkout, $relative, $main, $resolveParentReferences);
            }
        }
        if ($allowMissing && !Native::exists($checkout)) {
            return; // Docker bind references still matter before the first config write.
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

    public static function deliveryTree(string $path, int $device, ?callable $inspect = null): void
    {
        $walk = static function (string $directory) use (&$walk, $path, $device, $inspect): void {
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
                if ($kind !== 0040000) {
                    Native::require(in_array($kind, [0100000, 0120000], true) && $info['nlink'] === 1,
                        'Special or hard-linked source entry retained: '.$entry);
                }
                if ($inspect !== null) {
                    $inspect($entry, $info);
                }
                if ($kind === 0040000) {
                    $walk($entry);
                }
            }
        };
        $walk($path);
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
