# Run local accounts over checkout-owned HTTPS

Use this procedure for synthetic accounts only. It does not enroll a domain, change shared ingress or trust, or
publish MySQL or Mailpit. HTTP and shared previews are not account origins. Start in the selected checkout with
Bash, Docker, and an existing trusted local `mkcert` CA. [Build the frontend from `client/`](../../README.md#build-the-account-frontend-locally)
before continuing.
On a new machine, arrange trust separately before continuing; do not run `mkcert -install` as part of these steps.

## Prepare the account services

Copy the [secret-free Symfony defaults](../../README.md#environment-and-local-diagnostics) before starting. The
Compose `account` profile starts MySQL and Mailpit; Symfony’s `APP_ENV=local` enables the matching account
services, API and commands. Use both for this procedure. The Compose initializer and health check use MySQL
database `symfony_account` and user `symfony_app`; Symfony uses the
same name and user at the private service host `database`. No Compose- or dotenv-based host, name or user overrides
are supported for this profile. MySQL reads `/run/secrets/account_database_password` from the checkout's
`var/account/mysql-app`; Doctrine uses that same file in `/app/var/account/`. Leave `ACCOUNT_DATABASE_PASSWORD_FILE`
unset in this profile. The root password file `var/account/admin/mysql-root` is only for MySQL initialization;
Symfony never reads it. Nothing in dotenv initializes, renames, resets or migrates an existing volume.

On first setup only, create the MySQL files as a pair. If one exists or there is an existing database volume, stop
and reconcile the original credentials; never generate replacements for that volume. Generate only missing account
keys. Keep these files private and with this checkout's data.

```sh
(umask 077; set -C; mkdir -p var/account/admin &&
  test ! -e var/account/admin/mysql-root && test ! -e var/account/mysql-app &&
  openssl rand -hex 32 > var/account/admin/mysql-root &&
  openssl rand -hex 32 > var/account/mysql-app)
(umask 077; set -Ce; mkdir -p var/account
  for key in csrf auth access delivery; do
    if [ ! -e "var/account/$key.key" ]; then
      openssl rand -hex 32 > "var/account/$key.key"
    fi
  done)
./bin/runtime docker compose --profile account up -d --no-deps --wait --wait-timeout 120 database mailpit
```

Run each wrapper after the previous one succeeds. The optional profile uses the same checkout as `./bin/prepare`.
Do not use raw Compose or remove orphans. Reuse an already-ready profile and skip secret creation on repeat visits.

## Verify the database and apply pending migrations

Run from the intended checkout root. `inspect` must show that checkout and its project. Compare the database name
and server UUID returned by Doctrine with those from the selected project's `database` service. Both must match,
and the database name must be `symfony_account`. Stop on any mismatch or command failure.

```sh
./bin/runtime inspect
./bin/runtime docker compose exec -T database sh -ec '
  MYSQL_PWD=$(cat "$MYSQL_PASSWORD_FILE") mysql --protocol=TCP --host=127.0.0.1 \
    --user="$MYSQL_USER" --database="$MYSQL_DATABASE" --batch \
    --execute="SELECT DATABASE(), @@server_uuid"
'
./bin/console --env=local dbal:run-sql --connection=account 'SELECT DATABASE(), @@server_uuid'
./bin/console --env=local doctrine:migrations:status
./bin/console --env=local doctrine:migrations:list
```

The files are in [`database/migrations/`](../../database/migrations/). Their `App\Migrations` class names and
`doctrine_migration_versions` history are unchanged. After checking the target and list, run
`./bin/console --env=local doctrine:migrations:migrate --no-interaction`. It applies only pending versions.
Run `doctrine:migrations:status` again and check that `New` and `Executed Unavailable` are both zero. No migration
runs on HTTP boot. [ORM XML mappings](../../database/schema/) and [explicit seeds](../../database/seeds/) have
separate locations; neither is a reason to recreate the database.

### Inspect an interrupted migration before retrying

Stop other migration attempts. Recheck the database identity, then run the `status` and `list` commands above.
Compare the recorded versions with the statements in the affected migration file. Inspect the actual tables and
indexes using read-only commands; for example, for the first migration:

```sh
./bin/console --env=local dbal:run-sql --connection=account --force-fetch 'SHOW TABLES'
./bin/console --env=local dbal:run-sql --connection=account --force-fetch 'SHOW CREATE TABLE account_audit'
```

MySQL can commit schema changes before Doctrine records a version, so a missing history row does not prove the
migration did nothing. If the version is recorded and its schema matches, leave it applied. Retry an unrecorded
version only after verifying it made no changes. If history and schema disagree or the outcome is unclear, preserve
the data and history and ask the database maintainer for a reviewed repair or restore plan. Do not delete the
volume, drop tables, edit history, or rerun blindly.

## Start a loopback TLS listener

Read `project` in `./bin/runtime inspect`. Use that exact value below, with a distinct `.localhost` hostname and
an unused loopback port for this checkout. Different ports alone do not isolate host-only cookies. Confirm Docker
shows only the selected checkout's services on `${project}_app-network` before connecting the listener. Verify
`.localhost` resolves to loopback in your browser; if it does not, stop rather than editing shared DNS. Use these
variables in the same Bash shell for the rest of the procedure:

```sh
checkout=$(pwd -P)
project=project-symfony                    # Replace with the project from inspect.
host=project-symfony-account.localhost    # Choose a unique single label before .localhost.
port=18483                                # Choose a free loopback port, 1024–65535.
origin="https://$host:$port"
tls="$checkout/var/account/https/$host-$port"
image=nginx:1.30.7-alpine@sha256:bef154735288bc38d99fac41ae63730684bcc661503673a04a0f9bc526ba8598
```

Inspect the existing listener if one is already running; do not recreate it. Otherwise prepare its leaf and
configuration below. The leaf and config live in ignored checkout storage. This creates a leaf only, never a new
CA: stop if the existing CA files are absent or the browser cannot verify the resulting certificate.

```sh
(
  set -eC; umask 077
  [[ "$host" =~ ^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.localhost$ ]]
  [[ "$port" =~ ^[1-9][0-9]{3,4}$ ]] && (( port >= 1024 && port <= 65535 )) || exit 1
  ca=$(mkcert -CAROOT)
  test -f "$ca/rootCA.pem" && test -f "$ca/rootCA-key.pem" || exit 1
  mkdir -p "$checkout/var/account/https"
  mkdir "$tls"  # Refuse to overwrite an existing listener's files.
  mkcert -cert-file "$tls/leaf.pem" -key-file "$tls/leaf-key.pem" "$host"
  sed -e "s/@ACCOUNT_HOST@/$host/g" -e "s/@ACCOUNT_PORT@/$port/g" \
    etc/docker/nginx/account-https.conf.in > "$tls/nginx.conf"
)
```

If the pinned image is not local, fetch it using `rtk docker pull "$image"` (or `docker pull "$image"` outside
an RTK environment). Start the listener only after leaf and config preparation succeeded:

```sh
./bin/runtime docker run --detach --pull never --name "$project-account-https" \
  --network "${project}_app-network" -p "127.0.0.1:$port:8443" --read-only \
  --tmpfs /tmp:rw,noexec,nosuid,size=8m --user "$(id -u):$(id -g)" --cap-drop ALL \
  --security-opt no-new-privileges --memory 64m --pids-limit 32 \
  --mount "type=bind,src=$checkout/public,dst=/app/public,readonly" \
  --mount "type=bind,src=$tls,dst=/run/account-tls,readonly" \
  --entrypoint nginx "$image" -c /run/account-tls/nginx.conf -g 'daemon off;'
```

The wrapper labels the listener for this checkout. Nginx passes native TLS and the fixed origin directly to
`api:9000`; Symfony does not trust forwarded host or scheme. Inspect with `./bin/runtime docker ps`. Use the
[normal checkout shutdown](LOCAL_TOOLING.md#select-the-checkout) when authorized; it owns the labeled listener.

## Check readiness before using any credentials

In Bash, require all checks to succeed with normal trust. These discard the CSRF response (including its proof),
require the exact loopback peer and compare served assets with the ones built here. Then open `/` in your normal
browser with certificate verification on and check the Symfony workspace and the address bar. Stop on any
mismatch; never use an insecure TLS flag, a host override in the browser, or the HTTP preview for credentials.

```sh
(
  set -eo pipefail
  fetch() { curl --noproxy '*' --max-time 10 -fsS --resolve "$host:$port:127.0.0.1" "$@"; }
  for path in / /api/v1/auth/csrf; do
    test "$(fetch -o /dev/null -w '%{http_code} %{remote_ip} %{ssl_verify_result}' "$origin$path")" = '200 127.0.0.1 0'
  done
  for asset in bootstrap.js app.js app.css; do
    fetch "$origin/dist/$asset" | cmp - "public/dist/$asset"
  done
)
./bin/exec php -r 'exit(@file_get_contents("http://mailpit:8025/readyz") === false ? 1 : 0);'
```

## Deliver and read captured mail

[Bootstrap](../../README.md#invite-the-first-local-administrator) or create synthetic work only after readiness.
After readiness succeeds, record the already-checked origin in this checkout. Inspect the listener's checkout label,
loopback port and TLS config before recording it. Create the file once; when replacing a listener, remove the old
binding explicitly, rerun all readiness checks, then record the new binding. Do not copy it between checkouts.

```sh
(umask 077; set -C; printf '%s\n' "$origin" > var/account/verified-origin)
./bin/console --env=local app:account:deliver --no-interaction
```

The console uses that binding without re-entering the address. Do not set `APP_ORIGIN` in dotenv: if an explicit
runtime value is present it must match the binding exactly. Missing, invalid or different origins stop the worker
before it looks up or dispatches work. The receipt records readiness, not ongoing listener health; rerun the
readiness checks before delivery if the listener, checkout or configuration has changed. No HTTP or shared preview
fallback is used.

A batch dispatches at most 25 expired and 25 due entries per kind, not new invitations. Counts do not confirm
capture; after interruption reconcile status rather than blindly replaying. Mailpit captures only on the private
account network. Stable Message-IDs suppress repeats while the original capture remains in the catcher; this is
not exactly-once delivery. No public ports or external mail transport are needed.

To find only your synthetic address's captures, substitute that `.test` address below. The list shows IDs and
subjects, not credential bodies. Use a private terminal with no session recording for the second command; copy
only the link whose origin exactly matches `$origin`. Never share the text, link or fragment or write it to a log.

```sh
recipient=account-demo@example.test
./bin/exec php -r '
    $url = "http://mailpit:8025/api/v1/search?query=".rawurlencode("to:".$argv[1]);
    $data = json_decode(file_get_contents($url), true, flags: JSON_THROW_ON_ERROR);
    foreach ($data["messages"] as $mail) {
        if (count($mail["To"]) === 1 && $mail["To"][0]["Address"] === $argv[1]) {
            printf("%s\t%s\n", $mail["ID"], $mail["Subject"]);
        }
    }
' "$recipient"

read -r -p 'Capture ID from that list: ' capture
./bin/exec php -r '
    if (!preg_match("/\A[a-zA-Z0-9_-]+\z/", $argv[1])) { exit(1); }
    $data = json_decode(file_get_contents("http://mailpit:8025/api/v1/message/".$argv[1]), true, flags: JSON_THROW_ON_ERROR);
    if (count($data["To"]) !== 1 || $data["To"][0]["Address"] !== $argv[2]) { exit(1); }
    print $data["Text"];
' "$capture" "$recipient"
```
