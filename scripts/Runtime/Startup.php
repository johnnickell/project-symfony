<?php

declare(strict_types=1);

namespace SymfonyStarter\Runtime;

use RuntimeException;

/** Standalone startup; managed startup must not select or start another stack here. */
final readonly class Startup
{
    public function __construct(private Checkout $checkout, private array $command, private array $env)
    {
    }

    public function images(bool $gate = false): void
    {
        $this->phase('pinned image preparation', ['build', '--pull', 'api', ...($gate ? [] : ['server'])], imageBuild: true);
        if ($gate) {
            $this->phase('gate FPM readiness', ['up', '--detach', '--no-build', '--wait', '--wait-timeout', '120', 'api'], ['api']);
            $this->healthy(['api']);
        }
    }

    public function start(array $server, array $containers, bool $hasDatabase, Docker $docker, ?Ingress $ingress, array $gateway): void
    {
        $project = $this->checkout->project;
        $app = new ApplicationStartup($this->checkout->path, $project, $server, $ingress?->host);
        if ($ingress === null) {
            $this->requirePort($app->port, $containers);
        } else {
            $ingress->requireExclusiveGateway($this->checkout, $containers);
        }
        $probe = $ingress === null ? null : '/_fight/https-ingress/'.bin2hex(random_bytes(16));
        $app->configure($hasDatabase, $probe);
        $this->phase('pinned PHP and Nginx image preparation', ['build', '--pull', 'api', 'server'], imageBuild: true);
        $storage = ['database', 'redis', 'mercure'];
        $this->phase('pinned private service images', ['pull', '--policy', 'missing', ...$storage]);
        $this->phase('private service readiness', ['up', '-d', '--no-build', '--pull', 'never', '--wait', '--wait-timeout', '120', ...$storage], $storage);
        $this->healthy($storage);
        $this->prepareDependencies();
        $this->phase('FPM readiness', ['up', '-d', '--no-build', '--wait', '--wait-timeout', '120', 'api'], ['api']);
        $this->healthy(['api']);
        $this->migrate($app, $ingress !== null);
        // Recreate the edge so its bind mount sees the new inode after the atomic configuration write.
        $this->phase('checkout edge startup', ['up', '-d', '--no-build', '--no-deps', '--force-recreate', 'server'], ['server']);
        if ($ingress !== null) {
            $this->startGateway($docker, $ingress, $gateway, $app, $probe);
        }
        $app->verifyEdge();
        $ingress?->recheck($this->checkout);
        $app->recordOrigin();
        echo 'Compose ready: '.$project.' at '.$app->origin.($ingress === null ? ' (browser trust is explicit)' : '')."\n";
    }

    private function prepareDependencies(): void
    {
        $this->prepare('Composer lock install', ['composer.json', 'composer.lock'], 'vendor/autoload.php',
            ['cli', 'composer', 'install', '--no-interaction', '--prefer-dist', '--no-progress']);
        $this->phase('private browser form export', ['run', '--rm', '--no-deps', '-T', 'cli', 'php', 'scripts/form-validations.php', 'export']);
        foreach (['var/cache/npm', 'public/dist'] as $directory) {
            Native::mkdir($this->checkout->path.'/'.$directory);
        }
        $this->prepare('npm lock install', ['client/package.json', 'client/package-lock.json'], 'client/node_modules/.package-lock.json',
            ['assets', 'sh', '-ec', 'npm ci --cache ../var/cache/npm']);
        $this->phase('frontend build', ['run', '--rm', '--no-deps', '-T', 'assets', 'npm', 'run', 'build']);
    }

    private function prepare(string $name, array $paths, string $sentinel, array $args): void
    {
        $path = $this->checkout->path;
        $receipt = $path.'/var/local-runtime/'.$name.'.input';
        $hashes = [];
        foreach ($paths as $file) {
            $hash = @hash_file('sha256', $path.'/'.$file);
            Native::require(is_string($hash), 'Cannot fingerprint dependency input: '.$file);
            $hashes[] = $hash;
        }
        $fingerprint = implode("\n", $hashes)."\n";
        if (!is_file($path.'/'.$sentinel) || !is_file($receipt) || Native::read($receipt) !== $fingerprint) {
            $this->phase($name, ['run', '--rm', '--no-deps', '-T', ...$args]);
            Native::writePrivate($receipt, $fingerprint);
        }
    }

    private function migrate(ApplicationStartup $app, bool $enrolled): void
    {
        echo "Startup phase: Console origin and PostgreSQL selection\n";
        // Match bin/console's api service and the web environment; keep Dotenv errors private.
        $environment = '--env='.$app->appEnv;
        [$exit] = Native::process([...$this->command, 'exec', '-T', 'api', 'php',
            'scripts/Runtime/check-console-target.php', $environment, $app->origin, $this->checkout->project], $this->checkout->path,
            $this->env, capture: true, timeout: 30);
        Native::require($exit !== 3, 'Symfony Console APP_ORIGIN must be '.$app->origin.'; check checkout Dotenv settings');
        Native::require($exit !== 4, 'Symfony Console must select the checkout-owned PostgreSQL database');
        Native::require($exit === 0, 'Cannot verify Symfony Console APP_ORIGIN; inspect the local Symfony Runtime and Dotenv configuration');
        $this->phase('account migrations (not account setup)',
            ['exec', '-T', 'api', 'php', 'scripts/console.php', $environment,
                ...($enrolled ? ['--no-debug'] : []), 'doctrine:migrations:migrate', '--no-interaction'],
            hint: 'inspect the migration error above, then check status with ./bin/console '.$environment.' doctrine:migrations:status');
    }

    private function startGateway(Docker $docker, Ingress $ingress, array $env, ApplicationStartup $app, string $probe): void
    {
        $path = $this->checkout->path;
        $backend = $docker->ingressBackend();
        Native::writePrivate($path.'/var/local-runtime/gateway.conf', strtr(Native::read($path.'/etc/docker/nginx/gateway.conf.in'), [
            '@HOST@' => $ingress->host, '@BACKEND_IP@' => $backend,
        ]));
        $overlay = $path.'/compose.ingress.yaml';
        Native::require(is_file($overlay) && Native::canonical($overlay) === $overlay, 'Aliased or missing Symfony gateway overlay');
        $gateway = new self($this->checkout, [...$this->command, '--file', $overlay], array_replace($this->env, $env));
        $gateway->phase('Symfony gateway Compose model', ['config', '--quiet']);
        $ingress->recheck($this->checkout);
        $ingress->requireExclusiveGateway($this->checkout, $docker->guard());
        $gateway->phase('Symfony HTTPS gateway startup', ['up', '-d', '--no-build', '--no-deps', '--force-recreate',
            '--wait', '--wait-timeout', '40', 'https']);
        $gateway->healthy(['https']);
        $ip = $ingress->requireExclusiveGateway($this->checkout, $docker->guard(), running: true);
        $ingress->recheck($this->checkout);
        $app->waitHttps($probe, '204', 'ask the ingress operator to verify the exact DNS, certificate and front-door route',
            fn (): bool => $ingress->hasRoute($ip));
        Native::require($docker->ingressBackend() === $backend, 'Checkout backend changed during gateway startup; rerun the exact selection');
    }

    private function requirePort(int $port, array $containers): void
    {
        $owned = false;
        foreach ($containers as $container) {
            if (!$container['State']['Running']) {
                continue;
            }
            $labels = $container['Config']['Labels'] ?? [];
            foreach ($container['NetworkSettings']['Ports'] ?? [] as $bindings) {
                foreach ($bindings ?? [] as $binding) {
                    if ($binding['HostPort'] !== (string) $port) {
                        continue;
                    }
                    Native::require(($labels['io.fight.checkout'] ?? null) === $this->checkout->path
                        && ($labels['com.docker.compose.project'] ?? null) === $this->checkout->project
                        && ($labels['com.docker.compose.service'] ?? null) === 'server' && $binding['HostIp'] === '127.0.0.1',
                        "HTTPS port $port is already occupied by another service; select an unused HTTPS_PORT");
                    $owned = true;
                }
            }
        }
        if (!$owned) {
            $context = stream_context_create(['socket' => ['so_reuseaddr' => false]]);
            $listener = @stream_socket_server('tcp://127.0.0.1:'.$port, $code, $reason, STREAM_SERVER_BIND, $context);
            Native::require(is_resource($listener), "HTTPS port $port is unavailable ($reason); select an unused HTTPS_PORT");
            fclose($listener);
        }
    }

    private function phase(string $name, array $args, array $logs = [], string $hint = '', bool $imageBuild = false): void
    {
        echo 'Startup phase: '.$name."\n";
        $env = $imageBuild ? array_replace($this->env, ['BUILDX_NO_DEFAULT_ATTESTATIONS' => '1']) : $this->env;
        try {
            Native::run([...$this->command, ...$args], $this->checkout->path, $env);
        } catch (RuntimeException $error) {
            if ($logs !== []) {
                $hint = 'inspect ./bin/runtime docker compose logs '.implode(' ', $logs);
            }
            throw new RuntimeException($name.': '.$error->getMessage().($hint === '' ? '' : '; '.$hint), previous: $error);
        }
    }

    private function healthy(array $services): void
    {
        // Compose can exit successfully at the wait deadline without all services being healthy.
        $raw = Native::run([...$this->command, 'ps', '--format', 'json', ...$services], $this->checkout->path, $this->env, capture: true, timeout: 3);
        $rows = str_starts_with($raw, '[') ? Native::decode($raw) : array_map(Native::decode(...), Native::lines($raw));
        $byService = array_column($rows, null, 'Service');
        foreach ($services as $service) {
            $row = $byService[$service] ?? [];
            Native::require(($row['State'] ?? null) === 'running' && ($row['Health'] ?? null) === 'healthy',
                $service.' did not become healthy; inspect ./bin/runtime docker compose logs '.$service);
        }
    }
}
