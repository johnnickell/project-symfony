<?php

declare(strict_types=1);

namespace SymfonyStarter\Runtime;

final readonly class Ingress
{
    private const NETWORK = 'fight-local-ingress';

    private function __construct(
        private string $provider,
        private string $id,
        public string $host,
        private string $zone,
        private ?string $task,
    ) {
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

    /** Checks the maintained inventory without creating, removing or refreshing an ingress binding. */
    public static function requireRetiredBinding(Checkout $checkout, string $admin): void
    {
        $marker = $admin.'/fight-local-checkout-id';
        Native::require(!Native::exists($marker) || (Native::canonical($marker) === $marker && is_file($marker)),
            'Cannot qualify the original Fight checkout marker');
        $id = self::checkoutId($admin);
        $provider = self::supplier();
        if ($provider === null) {
            Native::require(!$checkout->enrolled && $id === null, 'Fight supplier required to verify retirement of the exact QA binding');
            return;
        }
        $registry = self::registry($provider);
        if (!array_key_exists($checkout->main, $registry['projects'])) {
            Native::require(!$checkout->enrolled && $id === null, 'Enrolled QA project missing from the configured Fight supplier; ask the enrollment owner');
            return;
        }
        $project = $registry['projects'][$checkout->main];
        $common = Native::run(['git', 'rev-parse', '--path-format=absolute', '--git-common-dir'], $checkout->main, capture: true);
        Native::require(is_array($project) && is_array($project['bindings'] ?? null) && dirname($admin) === $common.'/worktrees'
            && (!isset($project['repository_id']) || self::checkoutId($common) === $project['repository_id']),
            'Cannot qualify Fight project enrollment for QA retirement');
        $key = 'worktrees/'.basename($admin);
        Native::require(!array_key_exists($key, $project['bindings'])
            && ($id === null || !in_array($id, array_column($project['bindings'], 'id'), true)),
            'Fight binding remains; have its owner retire the exact QA binding and verify status before removing source');
    }

    private static function registry(string $provider): array
    {
        // Status returns existing rows only. Never call the create-capable ensure command.
        $registry = Native::decode(self::call([$provider.'/bin/local-domain', 'status'], $provider));
        Native::require(in_array($registry['version'] ?? null, [1, 2], true) && is_array($registry['projects'] ?? null),
            'Invalid Fight enrollment inventory');

        return $registry;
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

        $registry = self::registry($provider);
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

        $project = $registry['projects'][$checkout->main];
        Native::require(is_array($project) && is_array($project['bindings'] ?? null), 'Invalid Fight project enrollment');
        Native::require(!array_key_exists('app', $project) && !array_key_exists('reserved', $project),
            'Symfony startup does not support shared-zone assignments or reservations');
        $common = Native::canonical(Native::run(['git', 'rev-parse', '--absolute-git-dir'], $checkout->main, capture: true));
        $admin = Native::canonical(Native::run(['git', 'rev-parse', '--absolute-git-dir'], $checkout->path, capture: true));
        // Fight keys status rows by the native Git directory relative to the common directory.
        $key = '.';
        if ($checkout->isolated()) {
            $git = $checkout->path.'/.git';
            Native::require(dirname($admin) === $common.'/worktrees' && is_file($git) && !is_link($git),
                'Selected checkout does not have native Git metadata in the enrolled repository');
            $backlink = rtrim(Native::read($admin.'/gitdir'), "\n");
            Native::require(realpath(str_starts_with($backlink, '/') ? $backlink : $admin.'/'.$backlink) === $git,
                'Git metadata points to a different checkout');
            $key = substr($admin, strlen($common) + 1);
        }
        $binding = $project['bindings'][$key] ?? null;
        Native::require(is_array($binding), 'No existing Fight binding for the selected checkout; ask the Fight enrollment operator');
        $id = $binding['id'] ?? null;
        $host = $binding['host'] ?? null;
        $zone = $project['namespace'] ?? null;
        Native::require(is_string($zone) && preg_match('/\Alocal\.(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}\z/', $zone) === 1,
            'Invalid Fight project namespace');
        $prefix = $task === null ? '' : strtolower($task).'-[a-f0-9]{10}\.';
        Native::require(array_key_exists('task', $binding) && $binding['task'] === $task
            && is_string($id) && preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $id) === 1
            && is_string($host) && strlen($host) <= 253 && preg_match('/\A'.$prefix.preg_quote($zone, '/').'\z/', $host) === 1,
            'Fight returned an invalid binding for the selected checkout and TASK');
        Native::require(self::checkoutId($admin) === $id
            && (!isset($project['repository_id']) || self::checkoutId($common) === $project['repository_id']),
            'Fight binding identity is missing or stale; ask the Fight enrollment operator');

        return new self($provider, $id, $host, $zone, $task);
    }

    public function recheck(Checkout $checkout): void
    {
        $current = self::resolve($checkout, $checkout->isolated() ? $checkout->path : null, $this->task);
        Native::require($this == $current, 'Fight binding changed during startup; reconcile it with the enrollment operator');
    }

    /** Checks existing supplier resources; does not generate a leaf or operate the front door. */
    public function gatewayEnvironment(): array
    {
        $state = $this->provider.'/var/local-ingress';
        foreach (['nginx.conf', 'routes.tmpl', 'proxy-headers.conf'] as $name) {
            $installed = $state.'/'.$name;
            Native::require(is_file($installed) && !is_link($installed) && Native::canonical($installed) === $installed
                && Native::read($installed) === Native::read($this->provider.'/etc/docker/ingress/'.$name),
                'Installed Fight ingress configuration differs from the maintained supplier; ask the ingress operator');
        }
        $paths = ['certs/rootCA.pem', 'certs/'.$this->zone.'/localhost.pem', 'certs/'.$this->zone.'/localhost-key.pem'];
        [$ca, $leaf, $key] = array_map(static function (string $name) use ($state): string {
            $path = $state.'/'.$name;
            Native::require(is_file($path) && Native::canonical($path) === $path && !is_link($path),
                'Fight project TLS material missing or aliased; ask the ingress operator to prepare it');

            return $path;
        }, $paths);
        $openssl = getenv('FIGHT_INGRESS_OPENSSL') ?: 'openssl';
        $check = function (array $args) use ($openssl): string {
            [$status, $result] = Native::process([$openssl, ...$args], $this->provider, capture: true, timeout: 10, noInput: true);
            Native::require($status === 0, 'Fight project TLS preflight failed; ask the ingress operator to check the leaf, CA and OpenSSL capability');

            return trim($result);
        };
        $check(['verify', '-CAfile', $ca, '-verify_hostname', $this->host, $leaf]);
        $check(['x509', '-in', $leaf, '-noout', '-checkend', '86400']);
        $san = $check(['x509', '-in', $leaf, '-noout', '-ext', 'subjectAltName']);
        $names = explode(', ', trim(implode('', array_slice(Native::lines($san), 1))));
        sort($names);
        Native::require($names === ['DNS:*.'.$this->zone, 'DNS:'.$this->zone],
            'Fight leaf must cover the project base and its one-level wildcard; ask the ingress operator');
        Native::require($check(['x509', '-in', $leaf, '-noout', '-pubkey'])
            === $check(['pkey', '-in', $key, '-passin', 'pass:', '-pubout']), 'Fight project TLS leaf and key differ');

        [$context] = Native::query(['docker', 'context', 'inspect'], $this->provider);
        $endpoint = $context['Endpoints']['docker']['Host'] ?? '';
        Native::require(str_starts_with($endpoint, 'unix://') && (getenv('DOCKER_HOST') ?: $endpoint) === $endpoint
            && @filetype(substr($endpoint, 7)) === 'socket', 'Fight ingress needs the same local Unix Docker socket');
        [$network] = Native::query(['docker', 'network', 'inspect', self::NETWORK], $this->provider);
        Native::require(($network['Labels']['io.fight.ingress.owner'] ?? null) === $this->provider
            && $network['Name'] === self::NETWORK && $network['Scope'] === 'local' && $network['Driver'] === 'bridge',
            'Fight ingress bridge missing or foreign; ask the ingress operator');
        $ids = Native::lines(Native::run(['docker', 'ps', '-q', '--filter', 'label=com.docker.compose.project='.self::NETWORK],
            $this->provider, capture: true));
        Native::require(count($ids) === 2, 'Fight ingress services not running; ask the ingress operator');
        $mounts = [
            'nginx' => ['/etc/nginx/nginx.conf' => 'nginx.conf', '/etc/nginx/proxy-headers.conf' => 'proxy-headers.conf',
                '/etc/nginx/routes' => 'routes', '/etc/nginx/certs' => 'certs'],
            'docker-gen' => ['/etc/docker-gen/routes.tmpl' => 'routes.tmpl', '/run/fight-ingress' => '',
                '/etc/nginx/routes' => 'routes', '/etc/nginx/certs' => 'certs'],
        ];
        $services = [];
        foreach (Native::query(['docker', 'inspect', ...$ids], $this->provider) as $container) {
            $labels = $container['Config']['Labels'];
            $service = $labels['com.docker.compose.service'] ?? '';
            Native::require(($labels['io.fight.ingress.owner'] ?? null) === $this->provider && $container['State']['Running']
                && ($container['State']['Health']['Status'] ?? 'healthy') === 'healthy', 'Fight ingress services are foreign or unhealthy');
            Native::require($service !== 'nginx' || ($container['NetworkSettings']['Networks'][self::NETWORK]['NetworkID'] ?? null) === $network['Id'],
                'Fight Nginx is not on the owned ingress bridge');
            $attached = array_column($container['Mounts'], null, 'Destination');
            foreach ($mounts[$service] ?? [] as $target => $relative) {
                $source = $state.($relative === '' ? '' : '/'.$relative);
                Native::require(($attached[$target]['Type'] ?? null) === 'bind'
                    && Native::canonical($attached[$target]['Source']) === $source
                    && $attached[$target]['RW'] === ($service === 'docker-gen' && $relative === 'routes'),
                    'Live Fight ingress mounts differ from the maintained supplier; ask the ingress operator');
            }
            $services[] = $service;
        }
        sort($services);
        Native::require($services === ['docker-gen', 'nginx'], 'Unexpected Fight ingress services; ask the ingress operator');

        return ['SYMFONY_GATEWAY_HOST' => $this->host, 'SYMFONY_GATEWAY_CHECKOUT' => $this->id,
            'SYMFONY_GATEWAY_CERT' => $leaf, 'SYMFONY_GATEWAY_KEY' => $key];
    }

    public function requireExclusiveGateway(Checkout $checkout, array $containers, bool $running = false): ?string
    {
        $addresses = [];
        foreach ($containers as $container) {
            if (!$container['State']['Running']) {
                continue;
            }
            $labels = $container['Config']['Labels'] ?? [];
            $own = ($labels['com.docker.compose.project'] ?? null) === $checkout->project
                && ($labels['com.docker.compose.service'] ?? null) === 'https';
            $env = $container['Config']['Env'] ?? [];
            $claim = in_array('FIGHT_LOCAL_INGRESS=1', $env, true) && in_array('VIRTUAL_HOST='.$this->host, $env, true);
            if (!$own && !$claim) {
                continue;
            }
            Native::require($own && $claim && ($labels['io.fight.checkout'] ?? null) === $checkout->path
                && ($labels['com.docker.compose.project.working_dir'] ?? null) === $checkout->path
                && in_array('FIGHT_LOCAL_CHECKOUT='.$this->id, $env, true)
                && in_array('VIRTUAL_PORT=8443', $env, true) && in_array('VIRTUAL_PROTO=https', $env, true),
                'Conflicting Fight gateway claim; ask the runtime or ingress operator to reconcile it');
            $networks = $container['NetworkSettings']['Networks'] ?? [];
            Native::require(count($networks) === 2 && isset($networks[self::NETWORK], $networks[$checkout->project.'_app-network'])
                && !array_filter($container['NetworkSettings']['Ports'] ?? []),
                'Symfony gateway is not on the exact private and Fight networks without published ports');
            $ip = $networks[self::NETWORK]['IPAddress'] ?? '';
            Native::require(filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false, 'Missing Fight gateway IPv4 bridge address');
            $addresses[] = $ip;
        }
        Native::require($running ? count($addresses) === 1 : count($addresses) <= 1, 'Expected one exact Symfony HTTPS gateway');

        return $addresses[0] ?? null;
    }

    public function hasRoute(string $gatewayIp): bool
    {
        $routes = $this->provider.'/var/local-ingress/routes/routes.conf';
        Native::require(is_file($routes) && Native::canonical($routes) === $routes && !is_link($routes),
            'No owned Fight route file; ask the ingress operator');
        $name = preg_quote($this->host, '~');
        preg_match_all('~^server \{\n((?:[^\n]*\n)*?)^\}~m', Native::read($routes), $blocks);
        $matches = array_values(array_filter($blocks[1], static fn (string $block): bool =>
            preg_match('~^    server_name '.$name.';$~m', $block) === 1 && str_contains($block, '    listen 443 ssl;')));

        return count($matches) === 1 && str_contains($matches[0], 'proxy_pass https://'.$gatewayIp.':8443;')
            && str_contains($matches[0], 'proxy_ssl_name '.$this->host.';')
            && str_contains($matches[0], 'proxy_ssl_verify on;');
    }

    private static function checkoutId(string $admin): ?string
    {
        $marker = $admin.'/fight-local-checkout-id';
        return is_file($marker) && !is_link($marker) ? trim(Native::read($marker)) : null;
    }

    private static function call(array $args, string $provider): string
    {
        [$status, $result, $error] = Native::process($args, $provider, capture: true);
        Native::require($status === 0, 'Fight '.basename($args[0]).' '.$args[1].' failed (exit '.$status.')'
            .(trim($error) === '' ? '' : ': '.trim($error)));

        return $result;
    }
}
