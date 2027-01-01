# Run local accounts over checkout-owned HTTPS

Use the local stack for synthetic accounts only. An unenrolled checkout serves HTTPS on loopback. An enrolled
checkout uses Fight's verified HTTPS origin, a Symfony-owned TLS gateway and a private HTTP backend. Startup does not set up a shared domain,
change certificate trust, publish the HTTP backend or prepare an administrator.

## Shared account packages

This starter uses Fight Common 2.2.0 and Fight AccessControl 0.13.0.
The shared [bootstrap contract](https://github.com/johnnickell/fight-access-control/blob/b9cd0d8acb63ca1f127dfe2553cff0256e289372/docs/super-admin-bootstrap.md)
owns the account operation. Symfony provides the local Console, admission, PostgreSQL persistence and delivery capture.
The installation uses the existing managed roles and permissions.

## Prepare the account services

Use a fresh PostgreSQL installation. Its Compose volume is `<project>_database`. Earlier volumes
(`<project>_account-database` for MySQL and `<project>_account-postgres` for the previous PostgreSQL
layout), credentials and databases stay with their original checkout and revision.
If startup finds those resources for this selection, use a fresh checkout. Keep the old installation and
its unfinished bootstrap state intact. There is no import, in-place upgrade or reset procedure.

**Managed TASK:** follow [managed TASK startup](LOCAL_TOOLING.md#managed-task-startup) from the assigned
checkout. Set a free `HTTPS_PORT` in that checkout's `.env` if needed.
Use the original bound `up`. After it reports `services_ready`, get the
[verified loopback origin](#check-readiness-before-using-any-credentials) from the selected output.
Use bound `status` and `logs` to inspect failures; [recover through the same owner](BUILD.md#failure-diagnosis).
Do not switch to standalone preparation. Shared ingress adoption is separate.

**Standalone only:** from the intended checkout, copy `.env.example` to `.env` if needed. On native Linux, set the
[checkout's user and group](BUILD.md#preparation-and-isolation) first. Change `HTTPS_PORT` in each concurrent
checkout's `.env` or export it for that invocation.

```sh
if [ ! -e .env ]; then cp -n .env.example .env; fi
HTTPS_PORT=18483 ./bin/prepare
./bin/runtime inspect
./bin/runtime docker compose ps
```

Use the recipe above for an unenrolled standalone checkout. For an enrolled standalone primary use `./bin/up`.
For an enrolled standalone worktree run `./bin/up --worktree "$PWD" --task TASK-NNNNN` with its actual TASK ID. See
[enrollment prerequisites](LOCAL_TOOLING.md#automatic-local-domain-registration) before starting. Account readiness
uses the same checks in any `APP_ENV`. Enrolled web startup pins debug off and does not load private profiler
or test routes; use an unenrolled loopback checkout for `dev` diagnostics.

Standalone main defaults to `project-symfony`; unenrolled standalone worktrees keep their path-derived
`symfony-<hash>` names.
[Inspect any former main stack before switching names](LOCAL_TOOLING.md#adopt-the-main-project-name).
The Compose name is not the enrolled hostname. An unenrolled browser origin is
`https://<project>.localhost:<port>`; different ports alone do not isolate host-only cookies. New enrolled linked
runtimes use Fight's Compose identity and do not accept `COMPOSE_PROJECT_NAME` at startup. If you use an
explicit resource-name override in another mode, use the same value for all wrappers, including the gate and
down. A resource name owned by another checkout, an occupied loopback
port or a nonmatching `APP_ORIGIN` causes startup to stop rather than take over. Before local account readiness,
startup also checks the origin Symfony Console resolves through Dotenv, including `.env.local`. Leave
`APP_ORIGIN` unset or set it to the exact checkout origin; a conflicting value stops readiness and delivery.

```text
Unenrolled: Browser -- loopback TLS --> checkout Nginx
Enrolled:   Browser -- verified TLS --> Fight ingress -- verified TLS --> Symfony gateway
                                                                         |
                                                            private HTTP to checkout Nginx

Checkout app network:       Nginx -- FastCGI --> PHP-FPM
                            Nginx -- GET ------> Mercure, Mailpit UI (loopback dev only)
                            PHP   -- SMTP -----> Mailpit
                            Assets job writes public/dist for Nginx

Internal data network:   PHP-FPM and PHP CLI --> PostgreSQL, optional Redis
                            Nginx is not connected
```

The account API and CLI do not require a particular `APP_ENV`. Mailpit is opt-in and uses no host port.
Its UI is at `/_mail/` only on the unenrolled `dev` loopback edge. The edge allows mailbox browsing, not Mailpit SMTP, diagnostics
or administrative API calls. The private Mercure publisher URL is
`http://mercure/.well-known/mercure`; the same-origin path accepts only subscription methods. The hub requires
a subscriber credential. The app does not issue those credentials or publish events in this task. Redis uses
authentication and AOF with its own volume; no Symfony account or cache pool uses it by default.

Startup creates its own keys when missing, prepares pinned services and dependencies, builds the assets, applies
pending migrations, and waits for FPM and a verified application response. It never sets up an administrator or
sends mail. For standalone work only, follow logs after readiness with `./bin/up --logs` on main or
`./bin/up --worktree "$PWD" --logs` in a registered worktree (add `--task TASK-NNNNN` when enrolled). Ctrl+C stops log follow without shutting down.
For standalone startup failures, inspect `./bin/runtime docker compose ps -a` and the reported diagnostic
from the selected checkout. On either path, inspect a failed migration before retrying. Never reset data or
replace keys to make readiness pass.

### Find the selected application files

From a managed checkout, run `./bin/exec --runtime-output` after startup. Confirm that the returned `checkout`
and `compose_project` match the assignment. Use the returned `runtime_output` with `/symfony/var` appended
as the host application directory. It is mounted at `/app/var` in PHP; checkout `var/` is not that mount.
If output selection fails or does not match, stop rather than guessing a path. For standalone work the host
application directory is `var/` in the selected checkout.

Keep `account/`, `database/` and `local-runtime/` under that directory private. The loopback TLS leaf is
`local-runtime/tls/leaf.pem`.
PostgreSQL and the named Doctrine connections use `database` on port `5432`, the
`symfony` database and the `symfony_app` role. Compose and its edge pin them to this checkout.
PHP reads the role password from `database/postgres-app`. The PostgreSQL service reads
`database/admin/postgres-admin` for its separate administrator. If a password file is missing for an
existing PostgreSQL volume, restore the original files. Keep keys out of dotenv, asset builds and logs,
and preserve the corresponding private files when backing up local state.

## Configure direct HTTPS

For a separate runtime, set `APP_ORIGIN` to its exact canonical HTTPS origin (no path, trailing slash, or
explicit default port) in the web and Console configuration. Serve the app through an HTTPS entry point
that gives Symfony the actual HTTPS request context. Do not set arbitrary trusted proxies or treat
browser-supplied forwarding headers as transport authority. Direct account admission rejects untrusted
forwarding headers that reach Symfony. The enrolled Fight route discards them before the application, without
rejecting the request for that reason alone. The web entrypoint pins debug off unless the private `dev`
loopback edge enables diagnostics. Do not set the edge's `LOCAL_PRIVATE_DIAGNOSTICS` parameter on a separate
runtime.

Supply a dedicated PostgreSQL database, provisioned on an empty schema. Set `DATABASE_HOST`, `DATABASE_PORT`,
`DATABASE_NAME`, `DATABASE_USER` and `DATABASE_PASSWORD_FILE` to match that runtime.
The application and account rate admission use separate connections to the same database. Point
`ACCOUNT_CSRF_KEY_FILE`, `ACCOUNT_AUTH_KEY_FILE` and `ACCOUNT_SIGNING_KEY_FILE` at private runtime files;
keep the same keys across processes serving the same installation. Keep secrets out of dotenv and logs.
Run migrations explicitly through the Console. After installing Composer dependencies and before serving a
release, run `php scripts/form-validations.php export` from the application root with the runtime's PHP.
Keep the generated files under `var/storage/validations/` readable by the app and outside the web root.
Check that `GET /api/v1/validations/login` returns HTTP 200 with `form_name: login` and a
`revision`. Also check the HTTPS CSRF response, login and an authenticated request before calling
the account runtime ready.

Fight ingress and Mailpit are optional. To send credential mail, set `ACCOUNT_MAILER_DSN` to the deployment's
secret SMTP DSN and `ACCOUNT_MAIL_FROM` to a sender verified by the provider. Point
`ACCOUNT_DELIVERY_KEY_FILE` to the same private delivery key in the web and worker processes. Set
`ACCOUNT_DELIVERY_ORIGIN` to the exact HTTPS `APP_ORIGIN` in the worker environment. This enables the existing `app:account:deliver` command for
the deployment. For a one-off batch in production, run
`php scripts/console.php --env=prod --no-debug app:account:deliver` with that runtime's configuration. Use the
same command and environment for scheduled batches. Local Compose uses the verified checkout origin
and private Mailpit by default.

## Verify the database and apply pending migrations

Managed and standalone startup verify that native Console points to the selected PostgreSQL
database, public schema and Compose cluster name before applying migrations. Check the result
from the same assigned checkout:

```sh
./bin/console --env=local dbal:run-sql --connection=application "SELECT current_database(), current_schema(), current_setting('cluster_name'), current_setting('server_version'), current_setting('transaction_isolation')"
./bin/console --env=local doctrine:migrations:status
./bin/console --env=local doctrine:migrations:list
./bin/console --env=local dbal:run-sql --connection=application --force-fetch "SELECT tablename FROM pg_catalog.pg_tables WHERE schemaname = current_schema() ORDER BY tablename"
```

The database is `symfony`, the schema is `public` and the cluster name is the selected Compose
project. The migration list contains the PostgreSQL baseline and atomic bootstrap migration, with `New` and `Executed Unavailable` both
zero after startup. An HTTP login with a synthetic fixture created through the application database confirms
the app and Console agree. Compare the resulting account session and admission records through Console.

For direct HTTPS, confirm the database and schema with the database maintainer before running
`./bin/console --env=local doctrine:migrations:migrate --no-interaction`. Use the actual application
environment in place of `local` where applicable. An existing MySQL store or a PostgreSQL schema belonging
to another runtime is ineligible. The migration command checks for an empty schema or the installed
account baseline before initializing Doctrine migration history. Only [PostgreSQL migrations](../../database/postgresql/) are loaded.
The [historical MySQL migration files](../../database/migrations/) preserve the old migration history.

### Inspect an interrupted migration before retrying

For a managed TASK, check bound `logs` and `status` on the
[original selection](LOCAL_TOOLING.md#managed-task-startup). FPM waits for the migration on first startup.
If it is unavailable, keep the selected runtime and ask the database maintainer to review the failure.
If FPM is available, use the read-only schema and history commands above. Preserve the database and
recorded versions if the result is unclear. Resume with the original bound `up` after resolving the failure.

## Check readiness before using any credentials

For enrolled startup, a fresh route check reaches this checkout's private backend through Fight and the Symfony
TLS gateway. Startup also checks the local CSRF response and served assets at the selected HTTPS origin before
recording it in `account/verified-origin` under the [selected application directory](#find-the-selected-application-files).
For an enrolled origin, use the exact URL printed by
startup with ordinary DNS and certificate verification. For example (replace the origin with the printed one):

```sh
origin=https://local.example.com
curl --disable --noproxy '*' --max-time 3 --fail -o /dev/null "$origin/api/v1/auth/csrf"
```

For an unenrolled origin, use this runtime's own certificate. For managed work, after `up` reports
`services_ready`, set `app_var` to the selected absolute `<runtime_output>/symfony/var` path and take the
host and port from `$app_var/account/verified-origin`. An empty `urls` list does not preclude loopback HTTPS;
it means there is no shared URL. For standalone work, use `app_var=var` and the exact host and port printed
by startup. Replace the values in this standalone example:

```sh
host=symfony-example.localhost
port=18483
app_var=var
curl --noproxy '*' --cacert "$app_var/local-runtime/tls/leaf.pem" --max-time 3 --fail \
  --resolve "$host:$port:127.0.0.1" -o /dev/null "https://$host:$port/api/v1/auth/csrf"
```

For an enrolled browser check, use the existing Fight DNS and trust setup without host overrides or TLS bypass.
For an unenrolled browser check, explicitly trust only the selected `leaf.pem` in a local test profile
using its certificate manager. Check the hostname and certificate fingerprint before approval:
`openssl x509 -in "$app_var/local-runtime/tls/leaf.pem" -noout -fingerprint -sha256 -ext subjectAltName`.
Never import `key.pem` or disable verification. Open the exact reported origin and require the Symfony workspace
and a verified address bar. If your browser cannot trust a single leaf or resolve its `.localhost` hostname, use
another local test profile or stop and reconcile; do not edit system DNS or use a shared preview for credentials.

For any origin change, stop the checkout and confirm the new origin before explicitly moving the old
`account/verified-origin` binding under the selected application directory aside. Existing credential links
keep their original origin; choose whether to retain the original port before changing it. Do not just overwrite
the binding. A TLS certificate expiring or
missing one half needs explicit replacement or recovery while the stack is down. Ordinary restart never rolls keys.

## Prepare the first pending Super Admin

Complete [account readiness](#check-readiness-before-using-any-credentials) on a fresh local PostgreSQL
installation prepared by this checkout.

If you updated the code while retaining a previously prepared runtime, refresh its non-debug Symfony cache
from that same checkout before setup, inspection or recovery:

```sh
./bin/console --env=local --no-debug cache:clear
```

This rebuilds the checkout's compiled container; it is not a database reset or migration. If a bootstrap
attempt already ran and its outcome is uncertain, [inspect the original User ID](#inspect-an-interrupted-attempt-and-recover-delivery)
after the refresh instead of retrying setup.

With the checkout's normal local Console settings, run:

```sh
./bin/console access:bootstrap:admin admin@example.com --confirm
```

Use a private terminal: shell history can retain the address. Keep the User ID printed before dispatch so you
can inspect an interrupted attempt. The command refuses `--silent`.

Any existing User, regardless of role or state, closes bootstrap. The command does not promote an existing User.
A successful command uses the configured System actor and commits the pending User, both managed assignments,
a seven-day activation grant and the permanent bootstrap record together. Setup success does not mean the
invitation was delivered or the User activated.

For a managed TASK, add `COMPOSE_PROFILES=mailpit` to the isolated checkout’s ignored `.env` before starting its
runtime with `fight-project up`. After the bootstrap commits, run a private delivery batch in that checkout.

```sh
./bin/console --env=local --no-debug app:account:deliver --no-interaction
```

For standalone work, use the [delivery worker](#schedule-local-email-recovery) or the
[manual batch](#stop-the-worker-or-run-a-manual-batch). Use the captured activation link to set the
first password and open the administrator’s first session.

### Inspect an interrupted attempt and recover delivery

Look up the original User ID. Inspection reports the retained receipt and its original delivery ID separately
from the current User state and current delivery ID, when available. If the receipt is missing, current state
can still be inspected, but the original commit is unverified and recovery stays blocked.

```sh
./bin/console --env=local --no-debug access:bootstrap:invitation "$user_id" --no-interaction
```

If the command reports a confirmed failure before commit, resolve the cause and recheck eligibility before a new
attempt. When commit was uncertain, keep the original ID and inspect it first. A missing record, User or delivery
requires operator investigation. Bootstrap stays closed after commit, including after User or grant removal.

For recorded retryable failure, make the same unexpired generation due again. For recorded permanent failure,
request a successor before expiry. Use the currently observed delivery ID for the explicit operation. Run the
delivery worker afterwards.

```sh
./bin/console --env=local --no-debug access:bootstrap:invitation "$user_id" retry "$delivery_id" --confirm --no-interaction
./bin/console --env=local --no-debug access:bootstrap:invitation "$user_id" resend "$delivery_id" --confirm --no-interaction
```

Resend revokes that generation and creates a fresh seven-day grant for the same User and address. Recovery
refuses a stale delivery ID; inspect again before authorizing another operation. If the invitation has expired
or the address needs correction, escalate to the installation maintainer. Keep the retained User ID and delivery
IDs for investigation.

### Keep bootstrap closed during a restore

Before restoring PostgreSQL, pause bootstrap and invitation recovery. Remove `database/bootstrap-eligible` from
the [selected runtime directory](#find-the-selected-application-files), even when restoring into a newly prepared
checkout. Do not restore this file from a backup. Checkout provisioning writes it only when it first creates the
PostgreSQL keys without an existing database volume; ordinary startup does not recreate it. Without it, an empty
or incomplete account store cannot reopen bootstrap.

Restore the complete account store, including the permanent bootstrap record. If you cannot verify that the
record was retained, leave retry and resend paused and contact the installation maintainer. Use read-only
invitation inspection with the original User ID if available. Absence of the User, grant or record is not proof
that the installation was never bootstrapped.

## Schedule local email recovery

The optional Mailpit and scheduler commands below are for standalone work only. Do not run these
`bin/runtime docker` commands in a managed TASK. Start private Mailpit explicitly for local credential capture.
Start the optional worker from the same checkout after verifying readiness above. Normal `prepare` and `up`
start neither. The worker uses checkout-owned PostgreSQL and the local Compose SMTP defaults.
Use the checkout's selected environment in Console commands (these examples use `local`).

```sh
./bin/runtime docker compose up -d --wait mailpit
./bin/console --env=local --no-debug debug:scheduler account_delivery
./bin/runtime docker compose up -d --no-build --no-deps account-worker
./bin/runtime docker compose ps -a account-worker
./bin/runtime docker compose logs --timestamps --since 3m account-worker
```

Expect a `scan started` and `scan completed` pair on the next UTC minute, even if there is no work. A running
container or `debug:scheduler` listing alone is not readiness. Treat no progress for two minutes as stale;
check for an unfinished scan, a stopped worker or another consumer holding this checkout's schedule lock.
A `scan failed` line means the CLI did not finish successfully. Check the verified origin and private services,
then reconcile persisted delivery status. `scan completed` does not mean the provider delivered any mail.
The worker suppresses child output and logs neither credentials nor provider diagnostics.

The worker uses a checkout-local file lock; keep one worker and leave the lock file alone. Ticks during a
scan are skipped. After interruption the next minute scans persisted eligible work; missed ticks are not replayed.

### Stop the worker or run a manual batch

Before changing origin, running a manual batch or stopping the stack, ask only this worker to stop:

```sh
./bin/runtime docker compose kill --signal SIGTERM account-worker
./bin/runtime docker compose ps -a account-worker
```

This sends a graceful stop request without a forced-kill deadline. If a scan is running, wait for it to finish
and for `ps -a` to show the worker exited before stopping its dependencies. If it does not exit, do not assume
that nothing was sent; inspect its state and reconcile persisted status before attempting recovery.

Run `./bin/console --env=local app:account:deliver --no-interaction` from the same checkout to recover one batch
manually. Missing, invalid or different origins stop delivery. The written binding is not proof of ongoing
listener health; rerun the readiness check before delivery if anything changed. No HTTP or shared preview fallback is used.

## Read captured mail

Use this capture recipe with private Mailpit in the selected checkout.
[Bootstrap](../../README.md#invite-the-first-local-administrator) or create synthetic work only after readiness.

A batch dispatches at most 25 expired and 25 due entries per kind. Counts do not confirm capture; after
interruption, reconcile status instead of blindly replaying. Mailpit SMTP stays on the checkout's app
network. Stable Message-IDs suppress repeats while the original capture remains; this is not exactly-once.
Use the API from the selected `api` container rather than publishing a debug port. The list below shows only
IDs and subjects for the synthetic address:

```sh
recipient=account-demo@example.test
./bin/exec php -r '
    $url = "http://mailpit:8025/_mail/api/v1/search?query=".rawurlencode("to:".$argv[1]);
    $data = json_decode(file_get_contents($url), true, flags: JSON_THROW_ON_ERROR);
    foreach ($data["messages"] as $mail) {
        if (count($mail["To"]) === 1 && $mail["To"][0]["Address"] === $argv[1]) {
            printf("%s\t%s\n", $mail["ID"], $mail["Subject"]);
        }
    }
' "$recipient"
```

Use a private terminal with no session recording to read the selected message. Copy only the link whose
origin matches this checkout. Do not share or log its text, link or fragment.

```sh
read -r -p 'Capture ID from that list: ' capture
./bin/exec php -r '
    if (!preg_match("/\A[a-zA-Z0-9_-]+\z/", $argv[1])) { exit(1); }
    $data = json_decode(file_get_contents("http://mailpit:8025/_mail/api/v1/message/".$argv[1]), true, flags: JSON_THROW_ON_ERROR);
    if (count($data["To"]) !== 1 || $data["To"][0]["Address"] !== $argv[2]) { exit(1); }
    print $data["Text"];
' "$capture" "$recipient"
```

For a managed TASK, use the original `fight-project` selection to stop the stack and keep its data. See
[managed TASK retirement](LOCAL_TOOLING.md#managed-task-retirement) for `down`, which discards isolated storage.
For a standalone stack, after [stopping the worker](#stop-the-worker-or-run-a-manual-batch) if it is running, stop with
`./bin/down --worktree "$PWD"` (or bare `./bin/down` for main). Named data volumes, TLS and keys stay
for restart. If shutdown reports an older image, follow the [image upgrade steps](LOCAL_TOOLING.md#docker-build-cache-and-existing-images)
before removing its containers. [Explicit worktree retirement](LOCAL_TOOLING.md#retire-docker-before-source) is
different and can delete named volumes. Neither operation should change another checkout.
