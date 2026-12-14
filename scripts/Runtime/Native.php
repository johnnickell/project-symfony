<?php

declare(strict_types=1);

namespace SymfonyStarter\Runtime;

use RuntimeException;

final class Native
{
    public static function require(bool $condition, string $message): void
    {
        if (!$condition) {
            throw new RuntimeException($message);
        }
    }

    /** Runs without shell expansion and keeps captured diagnostics private */
    public static function process(
        array $args,
        string $cwd,
        ?array $env = null,
        bool $capture = false,
        ?int $timeout = 1800,
        bool $noInput = false,
        ?string $input = null,
    ): array {
        $files = [];
        try {
            if ($capture) {
                // Files avoid blocking a child that writes both streams.
                $files = [tmpfile(), tmpfile()];
                self::require(is_resource($files[0]) && is_resource($files[1]), 'Cannot capture command output');
            }
            $descriptors = $capture ? [1 => $files[0], 2 => $files[1]] : [];
            if ($input !== null) {
                $files['input'] = tmpfile();
                $stream = $files['input'];
                self::require(is_resource($stream) && fwrite($stream, $input) === strlen($input) && rewind($stream),
                    'Cannot prepare native command input');
                $descriptors[0] = $stream;
            } elseif ($noInput) {
                $descriptors[0] = ['file', '/dev/null', 'r'];
            }
            // Unspecified descriptors inherit the original fd, including its log offset.
            $process = @proc_open($args, $descriptors, $pipes, $cwd, $env);
            self::require(is_resource($process), 'Cannot start native command: '.$args[0]);
            if ($timeout === null) {
                return [proc_close($process), '', ''];
            }
            $deadline = hrtime(true) + $timeout * 1_000_000_000;
            do {
                $status = proc_get_status($process);
                if (!$status['running']) {
                    break;
                }
                if (hrtime(true) >= $deadline) {
                    proc_terminate($process, 9);
                    proc_close($process);
                    throw new RuntimeException('Native command timed out: '.implode(' ', array_slice($args, 0, 3)));
                }
                usleep(10_000);
            } while (true);
            $exit = proc_close($process);
            $exit = $status['signaled'] ? 128 + $status['termsig'] : ($status['exitcode'] >= 0 ? $status['exitcode'] : $exit);
            if (!$capture) {
                return [$exit, '', ''];
            }
            rewind($files[0]);
            rewind($files[1]);

            return [$exit, stream_get_contents($files[0]), stream_get_contents($files[1])];
        } finally {
            foreach ($files as $file) {
                if (is_resource($file)) {
                    fclose($file);
                }
            }
        }
    }

    public static function run(array $args, string $cwd, ?array $env = null, bool $capture = false, int $timeout = 1800, ?string $input = null): string
    {
        [$exit, $stdout] = self::process($args, $cwd, $env, $capture, $timeout, input: $input);
        self::require($exit === 0, 'Command failed (exit '.$exit.'): '.implode(' ', array_slice($args, 0, 3)));

        return trim($stdout);
    }

    public static function execute(array $args, string $cwd, ?array $env = null): never
    {
        self::require(chdir($cwd), 'Cannot enter selected checkout');
        // Resolve via the inherited PATH and replace PHP, preserving TTY and signal behavior.
        pcntl_exec('/usr/bin/env', $args, $env ?? getenv());
        throw new RuntimeException('Cannot execute '.$args[0]);
    }

    public static function lines(string $output): array
    {
        return $output === '' ? [] : explode("\n", $output);
    }

    public static function query(array $args, string $cwd, ?array $env = null): array
    {
        return self::decode(self::run($args, $cwd, $env, capture: true));
    }

    public static function decode(string $json): array
    {
        $value = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        self::require(is_array($value), 'Expected structured native configuration or result');

        return $value;
    }

    public static function json(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    public static function read(string $path): string
    {
        $value = @file_get_contents($path);
        self::require(is_string($value), 'Cannot read '.$path);

        return $value;
    }

    public static function exists(string $path): bool
    {
        clearstatcache(true, $path);

        return file_exists($path) || is_link($path);
    }

    public static function mkdir(string $path): void
    {
        self::require(is_dir($path) || @mkdir($path, 0700, true) || is_dir($path), 'Cannot create directory '.$path);
    }

    public static function beneath(string $path, string $parent): bool
    {
        return $path === $parent || str_starts_with($path, rtrim($parent, '/').'/');
    }

    /** Resolves through the existing ancestors, including dangling links */
    public static function canonical(string $path, int $depth = 0): string
    {
        self::require($depth < 64 && str_starts_with($path, '/'), 'Invalid or cyclic path');
        clearstatcache(true);
        $resolved = realpath($path);
        if ($resolved !== false) {
            return $resolved;
        }
        $parent = dirname($path);
        if (is_link($path)) {
            $target = readlink($path);
            self::require(is_string($target), 'Cannot read path alias');

            return self::canonical(str_starts_with($target, '/') ? $target : rtrim($parent, '/').'/'.$target, $depth + 1);
        }
        if ($path === '/') {
            return $path;
        }
        $prefix = self::canonical($parent, $depth + 1);

        return match (basename($path)) {
            '.' => $prefix,
            '..' => dirname($prefix),
            default => rtrim($prefix, '/').'/'.basename($path),
        };
    }

    public static function newFile(string $path, string $content): void
    {
        self::mkdir(dirname($path));
        $stream = @fopen($path, 'xb');
        self::require(is_resource($stream), 'Cannot exclusively create '.$path);
        try {
            self::require(fwrite($stream, $content) === strlen($content) && fflush($stream), 'Cannot write '.$path);
        } finally {
            fclose($stream);
        }
    }

    public static function writePrivate(string $path, string $content): void
    {
        self::require(!is_link($path), 'Refusing aliased runtime configuration: '.$path);
        $temporary = $path.'.tmp';
        self::newFile($temporary, $content);
        try {
            self::require(!is_link($path) && rename($temporary, $path), 'Cannot install runtime configuration: '.$path);
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }
}
