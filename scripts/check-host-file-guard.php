<?php

declare(strict_types=1);

use Fight\Tooling\MountGuard;
use SymfonyStarter\Runtime\Native;

require_once getenv('FIGHT_PHP_TOOLING').'/bootstrap.php';
require_once __DIR__.'/Runtime/Native.php';

[$script, $directory, $image] = $argv;
$fixture = realpath($directory);
Native::require($fixture !== false && is_dir($fixture) && scandir($fixture) === ['.', '..'], 'Expected an empty private fixture');
Native::require(preg_match('/\A(?:sha256:)?[0-9a-f]{64}\z/', $image) === 1, 'Expected the prepared API image ID');
$root = dirname(__DIR__);
$file = $fixture.'/retiring.json';
$peer = $fixture.'/unrelated.json';
$alias = $fixture.'/alias.json';

try {
    Native::require(file_put_contents($file, "synthetic\n") !== false && file_put_contents($peer, "unrelated\n") !== false
        && link($file, $alias), 'Cannot prepare disposable file-guard fixture');
    foreach ([
        [$peer, null],
        [$file, 'Docker mount overlaps a protected path'],
        [$fixture, 'Parent Docker mount visibility unavailable without executing in a peer'],
        [$alias, 'Docker bind aliases the protected file'],
    ] as [$source, $denial]) {
        $id = Native::run(['docker', 'create', '--pull=never', '--network', 'none', '--mount',
            'type=bind,src='.$source.',dst=/probe,readonly', $image], $root, capture: true);
        try {
            $observed = null;
            try {
                MountGuard::check($root, [$file]);
            } catch (RuntimeException $failure) {
                $observed = $failure->getMessage();
            }
            Native::require($denial === null ? $observed === null : str_starts_with($observed ?? '', $denial.': '.substr($id, 0, 12)),
                'Unexpected file-guard result for '.basename($source).': '.($observed ?? 'allowed'));
        } finally {
            Native::run(['docker', 'rm', $id], $root, capture: true);
        }
    }
    Native::require(file_get_contents($file) === "synthetic\n", 'Protected fixture changed');
    echo "File guard: disjoint bind allowed; exact, parent and alias binds held\n";
} finally {
    foreach ([$alias, $peer, $file] as $path) {
        if (is_file($path)) {
            unlink($path);
        }
    }
}
