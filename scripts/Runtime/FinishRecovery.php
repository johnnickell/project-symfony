<?php

declare(strict_types=1);

namespace SymfonyStarter\Runtime;

/** Historical retirement is read-only here; its original revision owns recovery. */
final class FinishRecovery
{
    public static function requireIdle(Checkout $checkout): void
    {
        $directory = $checkout->main;
        foreach (['.runs', 'handoffs', 'runtime-retirement'] as $name) {
            $directory .= '/'.$name;
            $stat = @lstat($directory);
            Native::require($stat === false || (($stat['mode'] & 0170022) === 0040000
                && $stat['uid'] === posix_getuid() && is_readable($directory) && is_executable($directory)),
                'Retirement recovery directory is aliased, shared or inaccessible: '.$directory);
        }
        $file = $directory.'/'.hash('sha256', $checkout->path).'.json';
        clearstatcache(true, $file);
        $stat = @lstat($file);
        if ($stat !== false) {
            Native::require(($stat['mode'] & 0170077) === 0100000 && $stat['uid'] === posix_getuid() && $stat['nlink'] === 1,
                'Unqualified retirement evidence; retain it: '.$file);
            $record = Native::decode(Native::read($file));
            Native::require(($record['path'] ?? null) === $checkout->path && ($record['main'] ?? null) === $checkout->main
                && ($record['schema'] ?? null) === 1 && ($record['phase'] ?? null) === 'complete',
                'Historical retirement is in progress or unverified; recover it on its original revision and tooling pair');
        }
        Native::require(!isset($checkout->locatorRecord()['finish']),
            'Historical retirement is in progress; recover it on its original revision and tooling pair');
    }
}
