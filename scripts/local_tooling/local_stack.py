"""Prepare and check the developer stack without enrolling host trust or accounts."""
import hashlib
import json
import os
import re
import secrets
import socket
import subprocess
import time

from .resources import Hold, require, run, write_private


ASSETS = ('bootstrap.js', 'app.js', 'app.css')


def private_file(path):
    require(path.is_file() and not path.is_symlink() and path.stat().st_mode & 0o077 == 0,
            'Expected a private regular checkout file: ' + str(path))


def new_file(path, content):
    path.parent.mkdir(parents=True, exist_ok=True)
    with path.open('x') as stream:
        stream.write(content)


def prepare_keys(checkout, project, host, has_database):
    state = checkout / 'var/local-runtime'
    state.mkdir(parents=True, exist_ok=True)
    require(state.resolve() == state, 'Local key directory must belong to this checkout')
    owner = state / 'project'
    if not owner.exists():
        new_file(owner, project + '\n')
    private_file(owner)
    require(owner.read_text().strip() == project,
            'Local keys already belong to another project; restore the original project name')

    account = checkout / 'var/account'
    require(account.resolve() == account and (account / 'admin').resolve() == account / 'admin',
            'Account key directories must belong to this checkout')
    pair = (account / 'admin/mysql-root', account / 'mysql-app')
    present = tuple(path.exists() or path.is_symlink() for path in pair)
    require(all(present) or (not any(present) and not has_database),
            'Missing MySQL key pair; reconcile the original credentials before startup')
    for path in (*pair, *(account / (name + '.key') for name in ('csrf', 'auth', 'access', 'delivery')),
                 *(state / (name + '.key') for name in ('redis', 'hub-publisher', 'hub-subscriber'))):
        if not path.exists():
            new_file(path, secrets.token_hex(32) + '\n')
        private_file(path)
        require(re.fullmatch(r'[a-fA-F0-9]{64}\n?', path.read_text()) is not None,
                'Invalid development key format: ' + str(path))

    tls = state / 'tls'
    tls.mkdir(exist_ok=True)
    require(tls.resolve() == tls, 'TLS directory alias refused')
    cert, key = tls / 'leaf.pem', tls / 'key.pem'
    present = tuple(path.exists() or path.is_symlink() for path in (cert, key))
    require(all(present) or not any(present), 'Incomplete TLS pair; inspect before replacing either file')
    if not any(present):
        run(['openssl', 'req', '-x509', '-newkey', 'ec', '-pkeyopt', 'ec_paramgen_curve:P-256',
             '-nodes', '-sha256', '-days', '365', '-subj', '/CN=' + host,
             '-addext', 'subjectAltName=DNS:' + host, '-addext', 'extendedKeyUsage=serverAuth',
             '-addext', 'basicConstraints=critical,CA:FALSE', '-out', cert, '-keyout', key], checkout)
        cert.chmod(0o600)
    private_file(cert)
    private_file(key)
    run(['openssl', 'verify', '-CAfile', cert, '-verify_hostname', host, cert], checkout, capture=True)
    return state, cert


def edge_settings(project, server):
    host = project + '.localhost'
    port = int(server['ports'][0]['published'])
    require(1024 <= port <= 65535, 'HTTPS_PORT must be between 1024 and 65535')
    origin = f'https://{host}:{port}'
    settings = server['environment']
    require(settings['LOCAL_REQUESTED_ORIGIN'] in ('', origin), 'APP_ORIGIN must be ' + origin)
    app_env = settings['LOCAL_APP_ENV']
    debug = settings['LOCAL_APP_DEBUG']
    require(re.fullmatch(r'[a-z][a-z0-9_]*', app_env), 'Invalid APP_ENV for local HTTPS')
    require(debug in ('', '0', '1', 'true', 'false'), 'Invalid APP_DEBUG for local HTTPS')
    return host, port, origin, app_env, debug


def require_port(checkout, project, port, containers):
    for container in containers:
        labels = container['Config'].get('Labels') or {}
        if not container['State']['Running']:
            continue
        for bindings in container['NetworkSettings'].get('Ports', {}).values():
            for binding in bindings or ():
                if binding['HostPort'] != str(port):
                    continue
                require(labels.get('io.fight.checkout') == str(checkout)
                        and labels.get('com.docker.compose.project') == project
                        and labels.get('com.docker.compose.service') == 'server'
                        and binding['HostIp'] == '127.0.0.1',
                        f'HTTPS port {port} is already occupied by another service; select an unused HTTPS_PORT')
                return
    with socket.socket() as listener:
        try:
            listener.bind(('127.0.0.1', port))
        except OSError as error:
            raise Hold(f'HTTPS port {port} is unavailable ({error.strerror}); select an unused HTTPS_PORT') from error


def phase(checkout, env, command, name, *args, logs=(), hint=''):
    print('Startup phase: ' + name, flush=True)
    try:
        run([*command, *args], checkout, env=env)
    except Hold as error:
        if logs:
            hint = 'inspect ./bin/runtime docker compose logs ' + ' '.join(logs)
        raise Hold(name + ': ' + str(error) + ('; ' + hint if hint else '')) from error


def healthy(checkout, env, command, *services):
    # Compose may return success at its wait deadline without every healthcheck passing.
    raw = run([*command, 'ps', '--format', 'json', *services], checkout, env=env, capture=True, timeout=3)
    rows = json.loads(raw) if raw.startswith('[') else [json.loads(line) for line in raw.splitlines()]
    status = {row['Service']: (row['State'], row['Health']) for row in rows}
    for service in services:
        require(status.get(service) == ('running', 'healthy'),
                f'{service} did not become healthy; inspect ./bin/runtime docker compose logs {service}')


def start(checkout, project, env, command, server, containers, has_database):
    host, port, origin, app_env, debug = edge_settings(project, server)
    require_port(checkout, project, port, containers)
    binding = checkout / 'var/account/verified-origin'
    if binding.exists() or binding.is_symlink():
        private_file(binding)
        require(binding.read_text().strip() == origin,
                'A different account origin is recorded; reconcile the old binding before changing HTTPS_PORT')
    print('Startup phase: checkout keys and assets input', flush=True)
    archive = checkout / 'var/cache/account-pack/fight-react-0.1.0.tgz'
    require(archive.is_file() and not archive.is_symlink(), 'Missing retained UI archive: ' + str(archive))
    state, cert = prepare_keys(checkout, project, host, has_database)
    config = (checkout / 'etc/docker/nginx/edge.conf.in').read_text()
    for token, value in {'HOST': host, 'PORT': str(port), 'ENV': app_env,
                         'MAIL_GATE': '' if app_env == 'dev' else 'return 404;',
                         'DEBUG_PARAM': f'fastcgi_param APP_DEBUG {debug};' if debug else ''}.items():
        config = config.replace('@' + token + '@', value)
    write_private(state / 'edge.conf', config)

    phase(checkout, {**env, 'BUILDX_NO_DEFAULT_ATTESTATIONS': '1'}, command,
          'pinned PHP and Nginx image preparation', 'build', '--pull', 'api', 'server')
    storage = ('database', 'redis', 'mercure', 'mailpit')
    phase(checkout, env, command, 'pinned private service images', 'pull', '--policy', 'missing', *storage)
    phase(checkout, env, command, 'private service readiness',
          'up', '-d', '--no-build', '--pull', 'never', '--wait', '--wait-timeout', '120', *storage, logs=storage)
    healthy(checkout, env, command, *storage)

    def prepare(name, paths, sentinel, service, *args):
        receipt = state / (name + '.input')
        fingerprint = '\n'.join(hashlib.sha256((checkout / path).read_bytes()).hexdigest() for path in paths) + '\n'
        if not sentinel.is_file() or not receipt.is_file() or receipt.read_text() != fingerprint:
            phase(checkout, env, command, name, 'run', '--rm', '--no-deps', '-T', service, *args)
            write_private(receipt, fingerprint)

    prepare('Composer lock install', ('composer.json', 'composer.lock'), checkout / 'vendor/autoload.php',
            'cli', 'composer', 'install', '--no-interaction', '--prefer-dist', '--no-progress')
    for directory in ('var/cache/npm', 'public/dist'):
        (checkout / directory).mkdir(parents=True, exist_ok=True)
    prepare('npm lock install', ('client/package.json', 'client/package-lock.json'),
            checkout / 'client/node_modules/.package-lock.json', 'assets', 'sh', '-ec',
            'node verify-pack.mjs && npm ci --cache ../var/cache/npm')
    phase(checkout, env, command, 'frontend build', 'run', '--rm', '--no-deps', '-T', 'assets', 'npm', 'run', 'build')
    phase(checkout, env, command, 'account migrations (not account setup)', 'run', '--rm', '--no-deps', '-T',
          'cli', 'php', 'scripts/console.php', '--env=local', 'doctrine:migrations:migrate', '--no-interaction',
          hint='inspect the migration error above, then check status with ./bin/runtime docker compose run '
               '--rm --no-deps -T cli php scripts/console.php --env=local doctrine:migrations:status')
    phase(checkout, env, command, 'FPM and TLS edge readiness', 'up', '-d', '--no-build', '--wait',
          '--wait-timeout', '120', 'api', 'server', logs=('api', 'server'))
    healthy(checkout, env, command, 'api')

    curl = ['curl', '--noproxy', '*', '--silent', '--fail', '--max-time', '3', '--cacert', cert,
            '--resolve', f'{host}:{port}:127.0.0.1']
    print('Startup phase: verified HTTPS application readiness', flush=True)
    deadline = time.monotonic() + 120
    path = '/api/v1/auth/csrf' if app_env == 'local' else '/'
    while True:
        try:
            status = run([*curl, '--output', os.devnull, '--write-out', '%{http_code}', origin + path],
                         checkout, capture=True, timeout=4)
            require(status == '200', 'Expected an application HTTP 200')
            break
        except Hold as error:
            if time.monotonic() + 8 > deadline:
                raise Hold('HTTPS application readiness failed; inspect ./bin/runtime docker compose logs api server') from error
            time.sleep(5)
    for asset in ASSETS:
        try:
            # Check actual served bytes without printing any response bodies.
            expected = (checkout / 'public/dist' / asset).read_bytes()
            received = subprocess.run([*curl, origin + '/dist/' + asset], cwd=checkout,
                                      capture_output=True, timeout=4)
            require(received.returncode == 0 and received.stdout == expected,
                    'Asset differs from the selected checkout: ' + asset)
        except Hold as error:
            raise Hold('HTTPS asset readiness failed; inspect ./bin/runtime docker compose logs server: ' + asset) from error
    if app_env == 'local' and not binding.exists():
        new_file(binding, origin + '\n')
    print(f'Compose ready: {project} at {origin} (browser trust is explicit)', flush=True)
