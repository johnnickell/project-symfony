<?php

declare(strict_types=1);

namespace SymfonyStarter\Runtime;

use RuntimeException;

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
        $path = $this->checkout->path;
        $project = $this->checkout->project;
        $host = $ingress?->host ?? $project.'.localhost';
        $port = $ingress === null ? (int) $server['ports'][0]['published'] : 443;
        Native::require($ingress !== null || ($port >= 1024 && $port <= 65535), 'HTTPS_PORT must be between 1024 and 65535');
        $authority = $ingress === null ? $host.':'.$port : $host;
        $origin = 'https://'.$authority;
        $settings = $server['environment'];
        Native::require(in_array($settings['LOCAL_REQUESTED_ORIGIN'], ['', $origin], true), 'APP_ORIGIN must be '.$origin);
        $appEnv = $settings['LOCAL_APP_ENV'];
        $debug = $settings['LOCAL_APP_DEBUG'];
        Native::require(preg_match('/\A[a-z][a-z0-9_]*\z/D', $appEnv) === 1, 'Invalid APP_ENV for local HTTPS');
        Native::require($ingress === null || $appEnv === 'local', 'Fight-enrolled startup requires APP_ENV=local; use an unenrolled checkout for private diagnostics');
        Native::require(in_array($debug, ['', '0', '1', 'true', 'false'], true), 'Invalid APP_DEBUG for local HTTPS');
        $binding = $path.'/var/account/verified-origin';
        $this->requireRecordedOrigin($binding, $origin);
        if ($ingress === null) {
            $this->requirePort($port, $containers);
        } else {
            $ingress->requireExclusiveGateway($this->checkout, $containers);
        }
        echo "Startup phase: checkout keys and assets input\n";
        $archive = $path.'/var/cache/account-pack/fight-react-0.1.0.tgz';
        Native::require(is_file($archive) && !is_link($archive), 'Missing retained UI archive: '.$archive);
        [$state, $cert] = $this->prepareKeys($ingress === null ? $host : null, $hasDatabase);
        $defaultEdge = <<<'NGINX'
            server {
                listen 8443 ssl default_server;
                ssl_reject_handshake on;
                return 421;
            }
            NGINX;
        $tls = <<<'NGINX'
            ssl_protocols TLSv1.2 TLSv1.3;
            ssl_certificate /run/local-tls/leaf.pem;
            ssl_certificate_key /run/local-tls/key.pem;
            NGINX;
        $probe = $ingress === null ? null : '/_fight/https-ingress/'.bin2hex(random_bytes(16));
        $config = strtr(Native::read($path.'/etc/docker/nginx/edge.conf.in'), [
            '@DEFAULT_EDGE@' => $ingress === null ? $defaultEdge : '',
            '@LISTEN@' => $ingress === null ? '8443 ssl' : '8080',
            '@TLS@' => $ingress === null ? $tls : 'absolute_redirect off;',
            '@HOST@' => $host, '@AUTHORITY@' => $authority, '@ORIGIN@' => $origin,
            '@INGRESS_PROBE@' => $probe === null ? '' : 'location = '.$probe.' { return 204; }',
            '@INGRESS_REQUEST@' => $ingress === null ? '' : 'if ($request !~ "^[^ ]+ /") { return 421; }',
            '@PORT@' => $ingress === null ? (string) $port : '443', '@ENV@' => $appEnv,
            '@MAIL_GATE@' => $appEnv === 'dev' && $ingress === null ? '' : 'return 404;',
            '@DEBUG_PARAM@' => $debug === '' ? '' : 'fastcgi_param APP_DEBUG '.$debug.';',
        ]);
        Native::writePrivate($state.'/edge.conf', $config);
        $this->phase('pinned PHP and Nginx image preparation', ['build', '--pull', 'api', 'server'], imageBuild: true);
        $storage = ['database', 'redis', 'mercure', 'mailpit'];
        $this->phase('pinned private service images', ['pull', '--policy', 'missing', ...$storage]);
        $this->phase('private service readiness', ['up', '-d', '--no-build', '--pull', 'never', '--wait', '--wait-timeout', '120', ...$storage], $storage);
        $this->healthy($storage);
        $this->prepare($state, 'Composer lock install', ['composer.json', 'composer.lock'], 'vendor/autoload.php',
            ['cli', 'composer', 'install', '--no-interaction', '--prefer-dist', '--no-progress']);
        foreach (['var/cache/npm', 'public/dist'] as $directory) {
            Native::mkdir($path.'/'.$directory);
        }
        $this->prepare($state, 'npm lock install', ['client/package.json', 'client/package-lock.json'], 'client/node_modules/.package-lock.json',
            ['assets', 'sh', '-ec', 'node verify-pack.mjs && npm ci --cache ../var/cache/npm']);
        $this->phase('frontend build', ['run', '--rm', '--no-deps', '-T', 'assets', 'npm', 'run', 'build']);
        $this->phase('account migrations (not account setup)',
            ['run', '--rm', '--no-deps', '-T', 'cli', 'php', 'scripts/console.php', '--env=local', 'doctrine:migrations:migrate', '--no-interaction'],
            hint: 'inspect the migration error above, then check status with ./bin/runtime docker compose run --rm --no-deps -T cli php scripts/console.php --env=local doctrine:migrations:status');
        $this->phase('FPM readiness', ['up', '-d', '--no-build', '--wait', '--wait-timeout', '120', 'api'], ['api']);
        $this->healthy(['api']);
        if ($appEnv === 'local') {
            $this->verifyConsoleOrigin($origin);
        }
        // Recreate the edge so its bind mount sees the new inode after the atomic configuration write.
        $this->phase('checkout edge startup', ['up', '-d', '--no-build', '--no-deps', '--force-recreate', 'server'], ['server']);
        if ($ingress !== null) {
            $this->startGateway($state, $docker, $ingress, $gateway, $origin, $probe);
        }
        $this->verifyEdge($cert, $host, $port, $origin, $appEnv);
        $ingress?->recheck($this->checkout);
        if ($appEnv === 'local') {
            if (!Native::exists($binding)) {
                Native::newFile($binding, $origin."\n");
            }
            $this->requireRecordedOrigin($binding, $origin);
        }
        echo 'Compose ready: '.$project.' at '.$origin.($ingress === null ? ' (browser trust is explicit)' : '')."\n";
    }

    private function startGateway(string $state, Docker $docker, Ingress $ingress, array $env, string $origin, string $probe): void
    {
        $path = $this->checkout->path;
        $backend = $docker->ingressBackend();
        Native::writePrivate($state.'/gateway.conf', strtr(Native::read($path.'/etc/docker/nginx/gateway.conf.in'), [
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
        $this->waitHttps($origin.$probe, $this->curl(null, $ingress->host, 443), '204',
            'ask the ingress operator to verify the exact DNS, certificate and front-door route',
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

    private function privateFile(string $path): void
    {
        clearstatcache(true, $path);
        Native::require(is_file($path) && !is_link($path) && (fileperms($path) & 0077) === 0,
            'Expected a private regular checkout file: '.$path);
    }

    private function requireRecordedOrigin(string $binding, string $origin): void
    {
        if (Native::exists($binding)) {
            Native::require(Native::canonical($binding) === $binding, 'Account origin file must belong to this checkout');
            $this->privateFile($binding);
            Native::require(VerifiedOrigin::read($binding) === $origin,
                'A different or invalid account origin is recorded; reconcile the old binding before startup');
        }
    }

    private function prepareKeys(?string $host, bool $hasDatabase): array
    {
        $checkout = $this->checkout->path;
        $state = $checkout.'/var/local-runtime';
        $account = $checkout.'/var/account';
        $tls = $state.'/tls';
        foreach ([$state, $account, $account.'/admin', $tls] as $directory) {
            Native::require(Native::canonical($directory) === $directory && !is_link($directory),
                'Local key directory must belong to this checkout');
        }
        $owner = $state.'/project';
        if (!Native::exists($owner)) {
            Native::newFile($owner, $this->checkout->project."\n");
        }
        $this->privateFile($owner);
        Native::require(trim(Native::read($owner)) === $this->checkout->project,
            'Local keys already belong to another project; restore the original project name');
        $rootKey = $account.'/admin/mysql-root';
        $appKey = $account.'/mysql-app';
        $present = (int) Native::exists($rootKey) + (int) Native::exists($appKey);
        Native::require($present === 2 || ($present === 0 && !$hasDatabase),
            'Missing MySQL key pair; reconcile the original credentials before startup');
        foreach ([$rootKey, $appKey, ...array_map(static fn (string $name): string => $account.'/'.$name.'.key', ['csrf', 'auth', 'access', 'delivery']),
            ...array_map(static fn (string $name): string => $state.'/'.$name.'.key', ['redis', 'hub-publisher', 'hub-subscriber'])] as $key) {
            if (!Native::exists($key)) {
                Native::newFile($key, bin2hex(random_bytes(32))."\n");
            }
            $this->privateFile($key);
            Native::require(preg_match('/\A[a-fA-F0-9]{64}\n?\z/D', Native::read($key)) === 1, 'Invalid development key format: '.$key);
        }
        Native::mkdir($tls);
        if ($host === null) {
            return [$state, null];
        }
        $cert = $tls.'/leaf.pem';
        $key = $tls.'/key.pem';
        Native::require(Native::exists($cert) === Native::exists($key), 'Incomplete TLS pair; inspect before replacing either file');
        if (!Native::exists($cert)) {
            Native::run(['openssl', 'req', '-x509', '-newkey', 'ec', '-pkeyopt', 'ec_paramgen_curve:P-256',
                '-nodes', '-sha256', '-days', '365', '-subj', '/CN='.$host, '-addext', 'subjectAltName=DNS:'.$host,
                '-addext', 'extendedKeyUsage=serverAuth', '-addext', 'basicConstraints=critical,CA:FALSE', '-out', $cert, '-keyout', $key], $checkout);
            Native::require(chmod($cert, 0600), 'Cannot protect TLS certificate file');
        }
        $this->privateFile($cert);
        $this->privateFile($key);
        Native::run(['openssl', 'verify', '-CAfile', $cert, '-verify_hostname', $host, $cert], $checkout, capture: true);

        return [$state, $cert];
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

    private function prepare(string $state, string $name, array $paths, string $sentinel, array $args): void
    {
        $path = $this->checkout->path;
        $receipt = $state.'/'.$name.'.input';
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

    private function verifyConsoleOrigin(string $origin): void
    {
        echo "Startup phase: Console account origin configuration\n";
        // Match bin/console's api service and documented local environment; keep Dotenv errors private.
        [$exit] = Native::process([...$this->command, 'exec', '-T', 'api', 'php',
            'scripts/Runtime/check-console-origin.php', '--env=local', $origin], $this->checkout->path,
            $this->env, capture: true, timeout: 30);
        Native::require($exit !== 3, 'Symfony Console APP_ORIGIN must be '.$origin.'; check checkout Dotenv settings');
        Native::require($exit === 0, 'Cannot verify Symfony Console APP_ORIGIN; inspect the local Symfony Runtime and Dotenv configuration');
    }

    private function curl(?string $cert, string $host, int $port): array
    {
        // Ignore curl configuration, proxy settings and environment overrides to the trust store.
        $curl = ['env', '-u', 'CURL_CA_BUNDLE', '-u', 'SSL_CERT_FILE', '-u', 'SSL_CERT_DIR',
            'curl', '--disable', '--noproxy', '*', '--silent', '--fail', '--max-time', '3'];
        if ($cert !== null) {
            array_push($curl, '--cacert', $cert, '--resolve', $host.':'.$port.':127.0.0.1');
        }

        return $curl;
    }

    private function waitHttps(string $url, array $curl, string $expected, string $hint, ?callable $route = null): void
    {
        $deadline = hrtime(true) + 120_000_000_000;
        do {
            if ($route === null || $route()) {
                [$exit, $code] = Native::process([...$curl, '--output', '/dev/null', '--write-out', '%{http_code}', $url],
                    $this->checkout->path, capture: true, timeout: 4);
                if ($exit === 0 && $code === $expected) {
                    return;
                }
            }
            if (hrtime(true) + 9_000_000_000 > $deadline) {
                throw new RuntimeException('HTTPS readiness failed; '.$hint);
            }
            sleep(5);
        } while (true);
    }

    private function verifyEdge(?string $cert, string $host, int $port, string $origin, string $appEnv): void
    {
        $path = $this->checkout->path;
        $curl = $this->curl($cert, $host, $port);
        $hint = $cert === null ? 'check Fight DNS, certificate and gateway readiness, then inspect the checkout logs'
            : 'inspect ./bin/runtime docker compose logs api server';
        echo "Startup phase: verified HTTPS application readiness\n";
        $this->waitHttps($origin.($appEnv === 'local' ? '/api/v1/auth/csrf' : '/'), $curl, '200', $hint);
        foreach (['bootstrap.js', 'app.js', 'app.css'] as $asset) {
            try {
                [$exit, $bytes] = Native::process([...$curl, $origin.'/dist/'.$asset], $path, capture: true, timeout: 4);
                Native::require($exit === 0 && $bytes === Native::read($path.'/public/dist/'.$asset), 'Asset differs from the selected checkout');
            } catch (RuntimeException $error) {
                throw new RuntimeException('HTTPS asset readiness failed for '.$origin.' ('.$asset.'); '.$hint, previous: $error);
            }
        }
    }
}
