<?php

declare(strict_types=1);

namespace SymfonyStarter\Runtime;

/** The finish marker survives both generated config and the selected Git worktree. */
final class FinishRecovery
{
    private static function path(string $main, string $checkout): string
    {
        $directory = $main;
        foreach (['.runs', 'handoffs', 'runtime-retirement'] as $name) {
            $directory .= '/'.$name;
            $stat = @lstat($directory);
            Native::require($stat === false || (($stat['mode'] & 0170022) === 0040000
                && $stat['uid'] === posix_getuid() && is_readable($directory) && is_executable($directory)),
                'Retirement recovery directory is aliased, shared or inaccessible: '.$directory);
        }

        return $directory.'/'.hash('sha256', $checkout).'.json';
    }

    public static function read(string $main, string $checkout): ?array
    {
        $file = self::path($main, $checkout);
        clearstatcache(true, $file);
        $stat = @lstat($file);
        if ($stat === false) {
            return null;
        }
        self::privateFile($stat, $file);
        $record = Native::decode(Native::read($file));
        Native::require(($record['path'] ?? null) === $checkout && ($record['main'] ?? null) === $main
            && ($record['schema'] ?? null) === 1 && in_array($record['phase'] ?? null, ['down', 'source', 'complete'], true)
            && preg_match('/\A[0-9a-f]{64}\z/D', $record['pair'] ?? '') === 1,
            'Invalid retirement recovery: '.$file);

        return $record;
    }

    /** @return resource Held by the caller through all finish effects. */
    public static function lock(string $main, string $checkout)
    {
        $file = self::path($main, $checkout).'.lock';
        Native::mkdir(dirname($file));
        $handle = @fopen($file, 'xb');
        if ($handle === false) {
            self::privateFile(@lstat($file), $file);
            $handle = @fopen($file, 'rb');
        }
        Native::require(is_resource($handle) && flock($handle, LOCK_EX | LOCK_NB), 'Retirement recovery is locked or unwritable: '.$file);

        return $handle;
    }

    private static function privateFile(array|false $stat, string $file): void
    {
        Native::require(is_array($stat) && ($stat['mode'] & 0170077) === 0100000
            && $stat['uid'] === posix_getuid() && $stat['nlink'] === 1,
            'Unqualified retirement evidence; retain it: '.$file);
    }

    public static function write(array $record): void
    {
        $file = self::path($record['main'], $record['path']);
        $temp = @tempnam(dirname($file), '.retirement-');
        Native::require(is_string($temp) && dirname($temp) === dirname($file), 'Cannot prepare durable retirement evidence: '.$file);
        try {
            $bytes = Native::json($record)."\n";
            $stream = @fopen($temp, 'wb');
            Native::require(is_resource($stream), 'Cannot open retirement evidence: '.$file);
            try {
                Native::require(fwrite($stream, $bytes) === strlen($bytes) && fflush($stream) && fsync($stream),
                    'Cannot record durable retirement evidence: '.$file);
            } finally {
                fclose($stream);
            }
            Native::require(@rename($temp, $file) && self::read($record['main'], $record['path']) === $record,
                'Cannot verify durable retirement evidence: '.$file);
        } finally {
            if (Native::exists($temp)) {
                @unlink($temp);
            }
        }
    }
}
