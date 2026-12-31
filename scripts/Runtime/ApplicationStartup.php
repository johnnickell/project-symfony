<?php

declare(strict_types=1);

namespace SymfonyStarter\Runtime;

use RuntimeException;

/** Application steps on an already selected checkout and Compose model. */
final readonly class ApplicationStartup
{
    public int $port;
    public string $origin;
    private string $host;
    private string $authority;
    private string $state;
    private string $account;
    private string $database;
    private string $edge;
    private ?string $cert;
    public string $appEnv;
    private string $debug;
    private bool $privateDiagnostics;

    public function __construct(
        private string $path,
        private string $project,
        array $server,
        private ?string $ingressHost,
        private ?string $output = null,
    ) {
        $this->host = $ingressHost ?? $project.'.localhost';
        $this->port = $ingressHost === null ? (int) $server['ports'][0]['published'] : 443;
        Native::require($ingressHost !== null || ($this->port >= 1024 && $this->port <= 65535), 'HTTPS_PORT must be between 1024 and 65535');
        $this->authority = $ingressHost === null ? $this->host.':'.$this->port : $this->host;
        $this->origin = 'https://'.$this->authority;
        $settings = $server['environment'];
        Native::require(in_array($settings['LOCAL_REQUESTED_ORIGIN'], ['', $this->origin], true), 'APP_ORIGIN must be '.$this->origin);
        $this->appEnv = $settings['LOCAL_APP_ENV'];
        $debug = $settings['LOCAL_APP_DEBUG'];
        Native::require(preg_match('/\A[a-z][a-z0-9_]*\z/D', $this->appEnv) === 1, 'Invalid APP_ENV for local HTTPS');
        Native::require(in_array($debug, ['', '0', '1', 'true', 'false'], true), 'Invalid APP_DEBUG for local HTTPS');
        $this->privateDiagnostics = $ingressHost === null && $this->appEnv === 'dev';
        $this->debug = $this->privateDiagnostics ? $debug : '0';
        $var = $output === null ? $path.'/var' : $output.'/var';
        $this->state = $var.'/local-runtime';
        $this->account = $var.'/account';
        $this->database = $var.'/database';
        $this->edge = $this->state.($output === null ? '/edge.conf' : '/nginx/edge.conf');
        $this->cert = $ingressHost === null ? $this->state.'/tls/leaf.pem' : null;
        $this->requireRecordedOrigin();
    }

    public function configure(bool $hasDatabase, ?string $probe = null): void
    {
        echo "Startup phase: checkout keys and HTTPS configuration\n";
        $this->prepareKeys($hasDatabase);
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
        $local = $this->ingressHost === null;
        $config = strtr(Native::read($this->path.'/etc/docker/nginx/edge.conf.in'), [
            '@DEFAULT_EDGE@' => $local ? $defaultEdge : '',
            '@LISTEN@' => $local ? '8443 ssl' : '8080',
            '@TLS@' => $local ? $tls : 'absolute_redirect off;',
            '@HOST@' => $this->host, '@AUTHORITY@' => $this->authority, '@ORIGIN@' => $this->origin,
            '@INGRESS_PROBE@' => $probe === null ? '' : 'location = '.$probe.' { return 204; }',
            '@INGRESS_REQUEST@' => $local ? '' : 'if ($request !~ "^[^ ]+ /") { return 421; }',
            '@PORT@' => (string) $this->port, '@ENV@' => $this->appEnv,
            '@PRIVATE_DIAGNOSTICS@' => $local ? '' : 'location ~ ^/_(?:wdt|profiler)(?:/|$) { return 404; }',
            '@MAIL_GATE@' => $this->privateDiagnostics ? '' : 'return 404;',
            '@DEBUG_PARAM@' => $this->debug === '' ? '' : 'fastcgi_param APP_DEBUG '.$this->debug.';',
            '@PRIVATE_WEB@' => $this->privateDiagnostics ? 'fastcgi_param LOCAL_PRIVATE_DIAGNOSTICS 1;' : '',
        ]);
        Native::require(Native::canonical($this->edge) === $this->edge, 'Edge configuration must belong to the selected environment');
        if (!is_file($this->edge) || Native::read($this->edge) !== $config) {
            Native::writePrivate($this->edge, $config);
        }
    }

    public function verifyEdge(): void
    {
        $hint = match (true) {
            $this->output !== null => 'inspect the assigned fight-project logs',
            $this->cert === null => 'check Fight DNS, certificate and gateway readiness, then inspect the checkout logs',
            default => 'inspect ./bin/runtime docker compose logs api server',
        };
        echo "Startup phase: verified HTTPS application readiness\n";
        $this->waitHttps('/api/v1/auth/csrf', '200', $hint);
        $curl = $this->curl();
        $dist = $this->output === null ? $this->path.'/public/dist' : $this->output.'/dist';
        foreach (['bootstrap.js', 'app.js', 'app.css'] as $asset) {
            try {
                [$exit, $bytes] = Native::process([...$curl, $this->origin.'/dist/'.$asset], $this->path, capture: true, timeout: 4);
                Native::require($exit === 0 && $bytes === Native::read($dist.'/'.$asset), 'Asset differs from the selected checkout');
            } catch (RuntimeException $error) {
                throw new RuntimeException('HTTPS asset readiness failed for '.$this->origin.' ('.$asset.'); '.$hint, previous: $error);
            }
        }
    }

    public function recordOrigin(): void
    {
        $binding = $this->account.'/verified-origin';
        if (!Native::exists($binding)) {
            Native::newFile($binding, $this->origin."\n");
        }
        $this->requireRecordedOrigin();
    }

    public function waitHttps(string $uri, string $expected, string $hint, ?callable $route = null): void
    {
        $curl = $this->curl();
        $deadline = hrtime(true) + 120_000_000_000;
        do {
            if ($route === null || $route()) {
                [$exit, $code] = Native::process([...$curl, '--output', '/dev/null', '--write-out', '%{http_code}', $this->origin.$uri],
                    $this->path, capture: true, timeout: 4);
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

    private function curl(): array
    {
        // Ignore curl configuration, proxy settings and environment overrides to the trust store.
        $curl = ['env', '-u', 'CURL_CA_BUNDLE', '-u', 'SSL_CERT_FILE', '-u', 'SSL_CERT_DIR',
            'curl', '--disable', '--noproxy', '*', '--silent', '--fail', '--max-time', '3'];
        if ($this->cert !== null) {
            array_push($curl, '--cacert', $this->cert, '--resolve', $this->authority.':127.0.0.1');
        }

        return $curl;
    }

    private function privateFile(string $path): void
    {
        clearstatcache(true, $path);
        Native::require(is_file($path) && !is_link($path) && (fileperms($path) & 0077) === 0,
            'Expected a private regular checkout file: '.$path);
    }

    private function requireRecordedOrigin(): void
    {
        $binding = $this->account.'/verified-origin';
        if (Native::exists($binding)) {
            Native::require(Native::canonical($binding) === $binding, 'Account origin file must belong to this checkout');
            $this->privateFile($binding);
            Native::require(VerifiedOrigin::read($binding) === $this->origin,
                'A different or invalid account origin is recorded; reconcile the old binding before startup');
        }
    }

    private function prepareKeys(bool $hasDatabase): void
    {
        $state = $this->state;
        $account = $this->account;
        $tls = $state.'/tls';
        foreach ([$state, $account, $this->database, $this->database.'/admin', $tls] as $directory) {
            Native::require(Native::canonical($directory) === $directory && !is_link($directory),
                'Local key directory must belong to this checkout');
        }
        $owner = $state.'/project';
        if (!Native::exists($owner)) {
            Native::newFile($owner, $this->project."\n");
        }
        $this->privateFile($owner);
        Native::require(trim(Native::read($owner)) === $this->project,
            'Local keys already belong to another project; restore the original project name');
        $rootKey = $this->database.'/admin/postgres-admin';
        $appKey = $this->database.'/postgres-app';
        Native::require(!Native::exists($account.'/admin/mysql-root') && !Native::exists($account.'/mysql-app'),
            'Legacy MySQL credentials remain; use a fresh checkout and retain its original state');
        $present = (int) Native::exists($rootKey) + (int) Native::exists($appKey);
        Native::require($present === 2 || ($present === 0 && !$hasDatabase),
            'Missing PostgreSQL key pair; reconcile the original credentials before startup');
        foreach ([$rootKey, $appKey, ...array_map(static fn (string $name): string => $account.'/'.$name.'.key', ['csrf', 'auth', 'access', 'delivery']),
            ...array_map(static fn (string $name): string => $state.'/'.$name.'.key', ['redis', 'hub-publisher', 'hub-subscriber'])] as $key) {
            if (!Native::exists($key)) {
                Native::newFile($key, bin2hex(random_bytes(32))."\n");
            }
            $this->privateFile($key);
            Native::require(preg_match('/\A[a-fA-F0-9]{64}\n?\z/D', Native::read($key)) === 1, 'Invalid development key format: '.$key);
        }
        // A restart or restored database must not recreate bootstrap eligibility.
        if ($present === 0 && !$hasDatabase) {
            Native::newFile($this->database.'/bootstrap-eligible', 'fresh local PostgreSQL installation'."\n");
        }
        Native::mkdir($tls);
        if ($this->cert === null) {
            return;
        }
        $key = $tls.'/key.pem';
        Native::require(Native::exists($this->cert) === Native::exists($key), 'Incomplete TLS pair; inspect before replacing either file');
        if (!Native::exists($this->cert)) {
            Native::run(['openssl', 'req', '-x509', '-newkey', 'ec', '-pkeyopt', 'ec_paramgen_curve:P-256',
                '-nodes', '-sha256', '-days', '365', '-subj', '/CN='.$this->host, '-addext', 'subjectAltName=DNS:'.$this->host,
                '-addext', 'extendedKeyUsage=serverAuth', '-addext', 'basicConstraints=critical,CA:FALSE', '-out', $this->cert, '-keyout', $key], $this->path);
            Native::require(chmod($this->cert, 0600), 'Cannot protect TLS certificate file');
        }
        $this->privateFile($this->cert);
        $this->privateFile($key);
        Native::run(['openssl', 'verify', '-CAfile', $this->cert, '-verify_hostname', $this->host, $this->cert], $this->path, capture: true);
    }
}
