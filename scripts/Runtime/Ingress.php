<?php

declare(strict_types=1);

namespace SymfonyStarter\Runtime;

final class Ingress
{
    public static function supplier(): ?string
    {
        $provider = getenv('FIGHT_INGRESS_SUPPLIER');
        if ($provider === false) {
            $base = getenv('XDG_CONFIG_HOME');
            $base = $base === false ? (getenv('HOME') ?: posix_getpwuid(posix_getuid())['dir']).'/.config' : $base;
            Native::require(str_starts_with($base, '/'), 'XDG_CONFIG_HOME must be absolute');
            $pointer = $base.'/fight/local-ingress.json';
            Native::require(Native::canonical($pointer) === $pointer, 'Aliased local ingress discovery refused');
            if (!is_file($pointer)) {
                return null;
            }
            $provider = Native::decode(Native::read($pointer))['supplier'];
        }
        Native::require(str_starts_with($provider, '/') && Native::canonical($provider) === $provider && is_file($provider.'/bin/local-domain'),
            'Configured local ingress supplier unavailable; repair its local discovery pointer');

        return $provider;
    }

    public static function prepare(Checkout $checkout, string $task, bool $buildOnly): void
    {
        $provider = self::supplier();
        Native::require($provider !== null, 'An explicit shared preview requires an enrolled supplier');
        $selector = $checkout->isolated() ? ['--worktree', $checkout->path] : [];
        [$status, $result, $error] = Native::process([$provider.'/bin/local-domain', 'ensure', '--project-root', $checkout->main,
            ...$selector, '--task', $task], $checkout->main, capture: true);
        Native::require($status === 0, trim($error) ?: 'Local host registration failed');
        Native::require(json_decode($result, true, flags: JSON_THROW_ON_ERROR) !== null, 'An explicit shared preview requires an enrolled supplier');
        if (!$buildOnly) {
            Native::run([$provider.'/bin/ingress', 'preview', '--consumer-root', $checkout->main, ...$selector], $provider);
        }
    }
}
