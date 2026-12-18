<?php

declare(strict_types=1);

use SymfonyStarter\Runtime\Checkout;
use SymfonyStarter\Runtime\Ingress;
use SymfonyStarter\Runtime\Native;

require_once getenv('FIGHT_PHP_TOOLING').'/bootstrap.php';
require_once __DIR__.'/Runtime/Native.php';
require_once __DIR__.'/Runtime/Checkout.php';
require_once __DIR__.'/Runtime/Ingress.php';

const INGRESS_USAGE = 'Usage: ./bin/ingress {preview|certificate|herd-config} [--supplier PATH] [--worktree PATH] '
    .'[--certificate-action {setup|renew|restore|status|remove}]';

/** Resolves only the consumer checkout; the ingress supplier owns route and certificate effects. */
function runIngress(array $arguments): int
{
    $action = null;
    $options = [];
    $keys = ['--supplier', '--worktree', '--certificate-action', '--help'];
    $parseOptions = true;
    while (($argument = array_shift($arguments)) !== null) {
        if ($parseOptions && $argument === '--') {
            $parseOptions = false;
            continue;
        }
        if ($parseOptions && str_starts_with($argument, '-')) {
            [$key, $value] = array_pad(explode('=', $argument, 2), 2, null);
            $matches = array_values(array_filter($keys, static fn (string $option): bool => str_starts_with($option, $key)));
            if ($key === '-h' || $matches === ['--help']) {
                if ($value !== null) {
                    return 2;
                }
                echo INGRESS_USAGE."\n";
                return 0;
            }
            if (count($matches) !== 1 || ($value === null && str_starts_with($arguments[0] ?? '-', '-'))) {
                return 2;
            }
            $options[$matches[0]] = $value ?? array_shift($arguments);
            continue;
        }
        if ($action !== null || !in_array($argument, ['preview', 'certificate', 'herd-config'], true)) {
            return 2;
        }
        $action = $argument;
    }
    $certificateAction = $options['--certificate-action'] ?? null;
    if ($action === null || ($certificateAction !== null
        && !in_array($certificateAction, ['setup', 'renew', 'restore', 'status', 'remove'], true))) {
        return 2;
    }
    $root = dirname(__DIR__);
    $selector = ($options['--worktree'] ?? '') === '' ? null : $options['--worktree'];
    $supplier = $options['--supplier'] ?? Ingress::supplier();
    Native::require($supplier !== null, 'Select --supplier or install a local ingress supplier first');
    Native::require(str_starts_with($supplier, '/') && realpath($supplier) === $supplier
        && is_file($supplier.'/bin/ingress') && is_executable($supplier.'/bin/ingress'),
        'Select an exact Fight Agent OS supplier checkout');
    // Resource-name overrides must not change native checkout selection. Keep supplier settings untouched.
    $environment = getenv();
    putenv('COMPOSE_PROJECT_NAME');
    $checkout = Checkout::select($root, $selector);
    $command = [$supplier.'/bin/ingress', $action, '--consumer-root', $checkout->main];
    if ($action === 'herd-config') {
        Native::require($selector === null, 'Herd config includes all registered previews for this framework');
    } elseif (($selector ?? ($root === $checkout->main ? null : $root)) !== null) {
        Native::require($checkout->isolated() && $checkout->path === ($selector ?? $root), 'Select an exact isolated worktree path');
        array_push($command, '--worktree', $checkout->path);
    }
    if ($certificateAction !== null) {
        Native::require($action === 'certificate', 'Certificate action belongs to the certificate command');
        array_push($command, '--certificate-action', $certificateAction);
    }
    Native::require(function_exists('pcntl_exec'), 'Fight PHP tooling needs pcntl_exec to run the ingress supplier');
    unset($environment['FIGHT_PHP_TOOLING'], $environment['FIGHT_TOOLING_PAIR']);
    Native::execute($command, $supplier, $environment);
}

try {
    $status = runIngress(array_slice($argv, 1));
    if ($status === 2) {
        fwrite(STDERR, INGRESS_USAGE."\n");
    }
    exit($status);
} catch (RuntimeException | JsonException | ValueError $error) {
    fwrite(STDERR, 'Framework ingress incomplete: '.$error->getMessage()."\n");
    exit(1);
}
