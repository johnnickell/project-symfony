<?php

declare(strict_types=1);

namespace SymfonyStarter\Runtime;

final readonly class Ingress
{
    private function __construct(private string $provider, private string $id, public string $host)
    {
    }

    public static function supplier(): ?string
    {
        $provider = getenv('FIGHT_INGRESS_SUPPLIER');
        if ($provider === false) {
            $base = getenv('XDG_CONFIG_HOME');
            $base = $base === false ? (getenv('HOME') ?: posix_getpwuid(posix_getuid())['dir']).'/.config' : $base;
            Native::require(str_starts_with($base, '/'), 'XDG_CONFIG_HOME must be absolute');
            $pointer = $base.'/fight/local-ingress.json';
            Native::require(Native::canonical($pointer) === $pointer, 'Aliased local ingress discovery refused');
            if (!Native::exists($pointer)) {
                return null;
            }
            Native::require(is_file($pointer) && !is_link($pointer), 'Invalid local ingress discovery pointer');
            $provider = Native::decode(Native::read($pointer))['supplier'] ?? null;
        }
        Native::require(is_string($provider) && str_starts_with($provider, '/') && Native::canonical($provider) === $provider
            && is_file($provider.'/bin/local-domain') && is_executable($provider.'/bin/local-domain')
            && is_file($provider.'/bin/ingress') && is_executable($provider.'/bin/ingress'),
            'Configured local ingress supplier unavailable; repair its local discovery pointer');

        return $provider;
    }

    public static function resolve(Checkout $checkout, ?string $selector, ?string $task): ?self
    {
        Native::require($task === null || ($checkout->isolated() && preg_match('/\ATASK-[0-9]{5}\z/', $task) === 1),
            'An enrolled TASK requires a linked checkout and --task TASK-NNNNN');
        $provider = self::supplier();
        if ($provider === null) {
            Native::require($task === null, 'An explicit TASK requires a configured Fight ingress supplier');
            return null;
        }

        // Read enrollment first: calling ensure without a TASK can create a linked binding from the branch.
        $registry = Native::decode(self::call([$provider.'/bin/local-domain', 'status'], $provider));
        Native::require(in_array($registry['version'] ?? null, [1, 2], true) && is_array($registry['projects'] ?? null),
            'Invalid Fight enrollment inventory');
        if (!array_key_exists($checkout->main, $registry['projects'])) {
            Native::require($task === null, 'The selected repository is not enrolled with the configured Fight supplier');
            return null;
        }
        Native::require(!$checkout->isolated() || ($selector === $checkout->path && $task !== null),
            'Select the exact enrolled worktree path with --worktree and --task TASK-NNNNN');

        if ($task !== null) {
            $record = $checkout->path.'/planning/tasks/'.substr($task, 5).'-TASK.md';
            Native::require(Native::canonical($record) === $record && is_file($record)
                && preg_match('/^id: '.$task.'$/m', explode("\n---\n", Native::read($record), 2)[0]) === 1,
                'Actual TASK record missing in the selected checkout');
        }

        $result = self::call([$provider.'/bin/local-domain', 'ensure', '--project-root', $checkout->main,
            ...self::selection($checkout), ...($task === null ? [] : ['--task', $task])], $provider);
        $binding = json_decode($result, true, flags: JSON_THROW_ON_ERROR);
        $id = $binding['id'] ?? null;
        $host = $binding['host'] ?? null;
        $zone = 'local\.(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}';
        $prefix = $task === null ? '' : strtolower($task).'-[a-f0-9]{10}\.';
        Native::require(is_array($binding) && array_key_exists('task', $binding) && $binding['task'] === $task
            && is_string($id) && preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $id) === 1
            && is_string($host) && strlen($host) <= 253 && preg_match('/\A'.$prefix.$zone.'\z/', $host) === 1,
            'Fight returned a missing or invalid binding for the selected checkout and TASK');

        return new self($provider, $id, $host);
    }

    public function preview(Checkout $checkout): void
    {
        // Hold supplier output: gateway readiness alone does not prove Symfony account readiness.
        self::call([$this->provider.'/bin/ingress', 'preview', '--consumer-root', $checkout->main,
            ...self::selection($checkout), '--expect-binding', $this->id.':'.$this->host], $this->provider);
    }

    private static function selection(Checkout $checkout): array
    {
        return $checkout->isolated() ? ['--worktree', $checkout->path] : [];
    }

    private static function call(array $args, string $provider): string
    {
        [$status, $result, $error] = Native::process($args, $provider, capture: true);
        Native::require($status === 0, 'Fight '.basename($args[0]).' '.$args[1].' failed (exit '.$status.')'
            .(trim($error) === '' ? '' : ': '.trim($error)));

        return $result;
    }
}
