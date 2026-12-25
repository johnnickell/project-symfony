# Fight Symfony Starter

[Land closeout](planning/CONVENTIONS.md#publication-closeout) owns accepted TASK/current-doc closure, exact live
PR validation and eligible owned local Git/Docker/storage retirement. Human merge remains separate, without a
tracked pending-merge queue or recurring post-merge planning chore. Historical evidence stays; planning is offline.

A Symfony project template for downstream teams to configure and deploy to their own environments. It provides a
starting point for applications built with Fight Common and Fight AccessControl. The Docker Compose setup below
is for local development and verification, not a deployment requirement.

Public source does not imply a release, Packagist publication, GitHub template enablement, or create-project
distribution.

## Local development

For a TASK bound to `fight-project`, use [managed TASK startup](docs/engineering/LOCAL_TOOLING.md#managed-task-startup).
After readiness, use the [recorded loopback origin](docs/engineering/LOCAL_ACCOUNT.md#check-readiness-before-using-any-credentials)
and run `./bin/build` from the assigned checkout. The commands below are for standalone main or existing
standalone work on its original revision.

```sh
if [ ! -e .env ]; then cp -n .env.example .env; fi
./bin/prepare                      # After placing the retained UI archive; see below
./bin/phpunit --testsuite Unit     # Focused iteration, not the complete gate
./bin/build
```

For standalone work, open only the HTTPS origin printed after startup verifies readiness. An unenrolled checkout uses
`https://<project>.localhost:<port>` with a checkout-owned certificate. An enrolled checkout uses Fight's
registered origin through a Symfony-owned gateway on the existing Fight ingress bridge. For an enrolled TASK
worktree, replace `./bin/prepare` above with `./bin/up --worktree "$PWD" --task TASK-NNNNN` (using the actual
TASK ID), then run `./bin/doctor`. Start the enrolled runtime before gate-only preparation in a fresh worktree;
startup will not rename or migrate an older project. The default loopback port is `18083`; choose a different
`HTTPS_PORT` for each concurrent unenrolled checkout. [Local account setup](docs/engineering/LOCAL_ACCOUNT.md) covers trust, readiness and safe restart.
`./bin/build` is the noninteractive completion gate used by GitHub Actions. For planning-only changes, run it
before preparing the application; [verified comparisons](docs/engineering/BUILD.md#choose-the-verification-lane)
run planning and whitespace checks offline. `planning/CONVENTIONS.md` defines the planning structure,
`planning/README.md` names the local planning authority, while `planning/tickets/BOARD.md` gives the current
human decision and TASK execution order. New work follows EPIC → TICKET → TASK; preserved legacy records retain
their original authority. The planning lifecycle is active; a future replacement for tracked planning is not
implemented. Read [Architecture](ARCHITECTURE.md), [Foundation](planning/FOUNDATION.md), and
[engineering guidance](docs/engineering/STANDARDS.md). Shared Pi skills use the local
[project context](docs/engineering/PROJECT_CONTEXT.md), with no copied suite or required Jev enrollment.

Prerequisites: Docker with Compose `up --wait` support, Bash, Git, OpenSSL, curl and the verified
[Agent OS host tooling](docs/engineering/LOCAL_TOOLING.md#agent-os-host-tooling). Install the verified tooling before
running preparation, build, planning, archive or ingress. These commands need neither system PHP nor Python.
Planning and archive use local files and Git; they do not need Docker. Application commands still use their
Symfony runtime. Portable read-only PHP commands can use a compatible system CLI.
For standalone work on native Linux, select your non-root `APP_UID` and `APP_GID` as described in
[Build guidance](docs/engineering/BUILD.md#preparation-and-isolation). On the standalone path, `./bin/prepare`
starts its own checkout and runs `./bin/doctor`; `./bin/prepare --gate-only` prepares PHP and locked Composer
dependencies without starting the local browser stack. Bare `./bin/up` works only from main; bare `./bin/down`
still targets main. In a standalone linked worktree, pass `--worktree "$PWD"` to these wrappers. Standalone
shutdown preserves named volumes and keys. Standalone main defaults to `project-symfony`; unenrolled standalone
worktrees keep their path-derived names.
If you previously used a hashed main project, [inspect both projects before switching names](docs/engineering/LOCAL_TOOLING.md#adopt-the-main-project-name).

### Environment and local diagnostics

Both the web entrypoint and the bare Symfony Console use Symfony Runtime and Dotenv. See
[Build preparation](docs/engineering/BUILD.md#preparation-and-isolation) for setup in your checkout. The standalone
recipe copies `.env.example` to `.env` to select `APP_ENV=local`; the example is not loaded automatically. A managed
TASK does not need this copy for startup. Keep `.env` and optional `.env.local` checkout-local and secret-free. For
example, set `APP_NAME="My Local Starter"` in `.env.local` to choose a local name.

Symfony uses process or server settings first, then dotenv values. For `APP_ENV=local`, it loads `.env` and
then the optional `.env.local`; it does not load `.env.local.local`. For other environments, it loads `.env`,
then `.env.local` (except in `test`), then `.env.<environment>` and `.env.<environment>.local` when present.
The local HTTPS edge passes the selected `APP_ENV` and exact origin to PHP-FPM. Choose the environment in
`.env` or in the shell, not `.env.local`. Compose gives the shell priority over this checkout's `.env`
for interpolation. Put other Symfony overrides such as `APP_NAME` in `.env.local`. Keep passwords and keys in
ignored storage as described in [local account setup](docs/engineering/LOCAL_ACCOUNT.md#prepare-the-account-services).

The same login and account API are available in every Symfony environment, including `prod` with `APP_DEBUG=0`.
Account requests require the configured exact HTTPS origin, private keys and, for persisted operations, a migrated
application database. See [direct HTTPS configuration](docs/engineering/LOCAL_ACCOUNT.md#configure-direct-https).
Fight ingress and Mailpit are optional local tools; neither is needed for login. If you do not use dotenv files,
set `APP_ENV` in the process environment and set `APP_RUNTIME_OPTIONS='{"disable_dotenv":true}'`.
This is an application configuration contract, not a production deployment guide.

For private web diagnostics, start an unenrolled checkout with `APP_ENV=dev` and `APP_DEBUG=1`, open `/`, and
follow the Web Debug Toolbar link to the profiler. It keeps only timing and memory for a plain homepage visit,
not request or response details, logs, SQL, commands, API traffic or other workspace routes. Outside that
private loopback mode, web debug is off; even `dev` or `test` dotenv selection does not load the profiler or
fixture routes. Flex records official recipe versions in `symfony.lock`; the starter
keeps its existing PHP configuration, wrappers, API boundary and private PostgreSQL/Mailpit rather than using
recipe-generated bootstrap, Compose database or mail settings.

### PHP security rebuild

The `bin/runtime` examples below are for standalone recovery on its original installation. For managed work,
use the bound supplier for lifecycle and inspection, then run the same focused PHP checks in the assigned checkout.

FPM and the container CLI build use [PHP **8.5.14 Bookworm**](https://www.php.net/archive/2026.php#2026-12-17-1),
pinned by exact tag and immutable multi-platform manifest. The FPM image includes the INI for PHP's separate
[October 23 precaution](https://www.php.net/archive/2026.php#2026-10-23-1):
`session.upload_progress.enabled=0` before request parsing. Compose mounts the checkout's copy of that INI.

From the intended checkout root, use `./bin/runtime docker compose config` and `./bin/runtime docker compose ps -a`
to verify the project and source mounts before rebuilding. New enrolled linked runtimes use Fight's linked
project identity, not a name override. Elsewhere an explicit `COMPOSE_PROJECT_NAME` changes the resource name,
not the selected checkout. If ownership checks refuse startup, do not bypass them or stop another checkout’s services.

For main, run from the main checkout:

```sh
./bin/up
```

For a registered worktree, run from that worktree:

```sh
./bin/up --worktree "$PWD"                      # Unenrolled
./bin/up --worktree "$PWD" --task TASK-NNNNN     # Enrolled; use the actual TASK ID
```

`up` pulls the pinned bases, builds the images and recreates changed services. It does not require `down` first.
After `up` succeeds, continue from the same checkout:

```sh
./bin/exec php -v
./bin/exec php-fpm -i | grep -E 'PHP Version|session.upload_progress.enabled'
./bin/doctor                       # Checks real CLI/FPM, extensions, coverage mode and platform
./bin/build
```

Require actual container FPM/CLI PHP 8.5.14 and `session.upload_progress.enabled => Off => Off` in the FPM output;
inspect `./bin/runtime docker compose images` for the running image identity. A container restart alone does not adopt a new
image. Do not serve requests using an old container while preparing its replacement. Unavailable pinned bases
must fail preparation: restore registry access rather than removing the digest, skipping the rebuild or falling
back to cached floating tags. Composer requires PHP >=8.5.14 and simulates 8.5.14 for dependency resolution;
that metadata alone is not runtime proof. The [Agent OS host CLI](docs/engineering/LOCAL_TOOLING.md#agent-os-host-tooling) has its own
version and checksum pins and does not serve application requests.

When running application checks locally, `./bin/build` uses the already-running, checkout-owned `api` service;
it does not build/pull images or install packages. Use explicit preparation to adopt the pinned image and locked dependencies. A failed base resolution
is fatal, not permission to use an older image. Later PHP security updates require a deliberate tag/digest change and review of the Composer floor, not an
update-on-start mechanism.

### HttpFoundation security baseline

The root `symfony/http-foundation` constraint is `^8.1.9`; the lock selects 8.1.9. This includes the fix for
CVE-2026-108082 and the subsequent whitespace-separator correction. For future authorized updates, retain this
minimum, select the latest compatible stable release, and verify locked/installed identity and
`./bin/composer audit --locked`. Do not suppress the advisory. Audit results are point-in-time dependency evidence,
not a deployment or globally clean security claim; no ongoing security gate is introduced here.

## Build the account frontend locally

The Symfony workspace shell consumes the retained `@fight/react@0.1.0` archive from Agent OS TASK-00598.
Use the [approved replacement archive](planning/tasks/00009-TASK.md#coordination) with the admin revocation keyboard
fix. It has the same package name and version as the historical archive, but the bytes and digest differ.
For managed work, follow [managed startup](docs/engineering/LOCAL_TOOLING.md#managed-task-startup) to supply the
archive and rebuild through the bound `up`. For standalone work on its original installation, place it at
`var/cache/account-pack/fight-react-0.1.0.tgz` before `./bin/prepare`. The pinned Node 24 service installs from
`client/package-lock.json` and builds. To rebuild a standalone checkout with its already installed dependencies, run
`./bin/runtime docker compose run --rm --no-deps -T assets npm run build`.

For standalone work only, rebuild automatically as you edit by running this in a separate terminal from the
prepared checkout:

```sh
./bin/runtime docker compose run --rm --no-deps -T assets npm run watch
```

Watch uses the same locked ESBuild bundle and writes only this checkout's `public/dist/`. Reload the page on
its existing HTTPS origin to see changes. No extra port or watcher starts with `up`. Press Ctrl+C to stop
watching without stopping the stack. Use the one-shot build for TypeScript checks. After dependency changes,
rerun preparation before starting watch again.

The asset build verifies the archive again, checks public TypeScript exports and writes JavaScript, CSS and the
Fight mark and favicon to `public/dist/`. The SVGs come unchanged from the installed Fight Common package’s
[identity assets](https://github.com/johnnickell/fight-common/blob/v1.5.1/docs/identity.md) (MIT, copyright 2026
John Nickell). The build includes its license as `public/dist/fight-identity-LICENSE.txt`. Open `/` on the
running checkout to see the Symfony workspace. Twig serves the HTML and only same-origin scripts, styles and
requests are allowed. Follow the [local account setup](docs/engineering/LOCAL_ACCOUNT.md) to trust the checkout-owned
HTTPS origin and check readiness before using credentials.

Extend the workspace in [`client/app.tsx`](client/app.tsx). It owns the routes, URL options and permission-based link visibility.
`client/workspace-frame.tsx` presents open groups in a desktop rail and a keyboard-accessible drawer on narrow
screens. Sign-in, activation and reset use the simpler shared layout. The frame uses public shared controls;
`client/brand.css` owns Symfony’s layout and palette. Users, Roles and Permissions use the pack's no-search table
policies. A separate host-owned table can enable `search` on its `TablePolicy` and use `useTableLocation` and
`TableSearch` with a host query that filters before paging. Never put credentials in URL options.

### Private local services

Only the unenrolled Nginx edge publishes a host port, bound to loopback. Nginx, PHP, assets, Mercure and optional Mailpit share the checkout's
app network. PHP also joins the internal data network with PostgreSQL and Redis; Nginx never joins it. Redis is
opt-in, and account publication is disabled. Startup applies existing account migrations but does not create a user or send mail.
See [local account setup](docs/engineering/LOCAL_ACCOUNT.md) for explicit migration, administration and mail capture.

### Account API

Export the private OpenAPI 3.1 document from the prepared checkout:

```sh
mkdir -p var/reports
./bin/exec php scripts/account-openapi.php > var/reports/account-openapi.json.tmp &&
  mv var/reports/account-openapi.json.tmp var/reports/account-openapi.json
```

The export uses Symfony’s `local` route collection for methods and paths, the Actions’ OpenAPI attributes for
inputs, the Responders’ attributes for responses, and the installed AccessControl schema carriers for reused types. It is not served over
HTTP. The public `GET /api/v1/validations/{formName}` route returns only the five packed forms’ shape rules.

With the required account configuration, Symfony serves login, activation, password reset and password change,
along with CSRF bootstrap, `GET /api/v1/me`, session refresh and logout. Separately authorized users can list or revoke
sessions and inspect, retry, resend or correct persisted invitation work. Recovery does not issue a new account
or send mail directly; refetch status and use the local worker. Issuing an invitation requires `INVITE_USERS`.
Elevated invitations also require `ASSIGN_SUPER_ADMIN` and explicit confirmation. A 201 confirms the account,
assignment, audit and recorded delivery work, not receipt. If issuance is incomplete, do not retry it. Read
invitation status for the retained identity if available and use only the permitted recovery path.

The protected Users directory supports detail, disable, enable, restore, and role assignment and removal. It
has no delete endpoint. Each operation needs its own live permission; elevation also needs separate permission
and confirmation. Managed Super Admin removal is not available over HTTP. Refetch after acknowledgements or
uncertain outcomes rather than retrying a mutation. Roles and read-only Permissions support catalog list and
detail, and the role membership read shows only actual assignments. Lists support bounded `page` and `per_page`,
`sort` by `ID` or `Created` (`Name` is also valid for Roles and Permissions), and `order` by `asc` or `desc`.
They do not accept search.

Custom roles can be created, renamed or removed under separate permissions. Rename and removal require the
exact revision shown by the server; removal also requires confirmation. Stale intent and write conflicts both
return a safe HTTP 409. Symfony returns HTTP 404 for a missing target; this is not a stale-edit response.
Refetch and confirm again instead of retrying. Managed roles cannot be edited, and a role still assigned to a user
cannot be removed. A separate permission admits confirmed grants and revocations
one permission at a time; only eligible permissions can be added. Read current membership after changes;
these actions do not return a membership snapshot.

The enrolled Fight route discards untrusted forwarding headers without rejecting the whole request for that
reason alone. The private checkout edge sets the HTTPS context itself. Outside Fight, account admission still
rejects untrusted forwarding headers that reach Symfony; `APP_ORIGIN` does not make them trustworthy. One
stateless Symfony firewall verifies the access credential and
resolves the current User, session and permissions before the protected Action runs. Tokens expire after 15 minutes;
rotating the server-only signing key invalidates earlier access tokens without revoking refresh sessions. Approved
no-bearer methods use their own origin, cookie and CSRF checks as applicable. Refresh rejects an Authorization header.
Use Logout for the current session.
Administrative revocation requires a short explanation without secrets or URLs. The audit record keeps the
trimmed explanation; it is not returned by the API. Refresh and nonce cookies are host-only
and scoped to `/api/v1/auth`. Activation and reset require the credential from the local message link. Reset
requests acknowledge receipt, not delivery or whether an account exists. A completed reset or password change
revokes the account's active sessions and requires a new login. Do not automatically retry a failed credential
mutation: it may have committed before the failure.

New passwords require 8–128 Unicode code points, with an uppercase letter, a lowercase letter, a number and
punctuation or a symbol. Symfony checks the pinned [offline common-password corpus](resources/passwords/NOTICE.md)
without sending or changing the password. A missing or changed corpus blocks password setting. The corpus is a
bounded list, not a complete breach check. Documented setup does not authorize testing against another app or production.

### Invite the first local administrator

After completing [local account readiness](docs/engineering/LOCAL_ACCOUNT.md#check-readiness-before-using-any-credentials),
write one synthetic email address with mode `0600` to `account/first-admin` under the
[selected application `var` directory](docs/engineering/LOCAL_ACCOUNT.md#find-the-selected-application-files).
That is `<runtime_output>/symfony/var/account/first-admin` for managed work or `var/account/first-admin` in a
standalone checkout. From the selected checkout run
`./bin/console --env=local app:account:bootstrap --confirm --no-interaction`. The CLI reserves that exact canonical
address for this database, installs the scoped managed roles and permissions, and verifies the saved invitation,
assignment and corresponding audit records. It never sets a password or sends the invitation itself. For
standalone work, start private Mailpit to capture the synthetic invitation, then use the
[optional scheduler](docs/engineering/LOCAL_ACCOUNT.md#schedule-local-email-recovery) or the
[one-shot delivery command](docs/engineering/LOCAL_ACCOUNT.md#stop-the-worker-or-run-a-manual-batch) with the verified origin.

If bootstrap is interrupted, keep the same configured address and rerun the command to reconcile committed work.
A different address or an unrelated existing account cannot take over the reservation. Bootstrap does not issue
another grant or restore authority if the completed account later changes; recovery from a lapsed invitation needs
its own admitted path. The reserved identity cannot become active before bootstrap completion. The activation
route is implemented, but the browser journey still requires a verified checkout-owned HTTPS origin.
Standalone `./bin/down` preserves the account volume. For a managed TASK, use the bound `stop` to retain
it for restart; [managed retirement](docs/engineering/LOCAL_TOOLING.md#managed-task-retirement) discards it.

## Quality gate

Fight Common and Fight AccessControl use released `^1.4` and `^0.11` Composer constraints, respectively.
Installing AccessControl does not itself expose its capabilities as application endpoints. After explicit preparation,
`./bin/build` validates planning on the host. Fresh application verification runs named, fail-fast PHP phases in Compose `api`: runtime/locked
dependency readiness, strict Composer validation and platform requirements, PHP syntax, a bare Symfony test-kernel
boot diagnostic, the installed `FightCommon` PHPCS standard, PHPStan, both Deptrac checks, Rector dry-run, exact
Unit coverage, and Integration and Functional journeys. Each suite runs once; Unit evidence remains at `var/reports/coverage/unit/clover.xml` after the gate.
Hosted CI explicitly prepares and uses this same gate against the source head, not a parallel pipeline.

The Symfony adapter boundary lives under `src/Adapter/`. `public/index.php` wraps `App\Adapter\Kernel` with
`AccountWebKernel`, which keeps Fight Common's JSON middleware for non-account requests.
Shared providers are registered by capability under `config/common/`; messaging and templating compiler-pass proof
is test-owned, and production has no event-sourcing infrastructure. [Build guidance](docs/engineering/BUILD.md)
documents preparation, phases, durable Unit evidence and failure diagnosis; [Scratch](docs/engineering/SCRATCH.md) owns categorized
ignored evidence and reversible legacy relocation. Independent [Review](docs/engineering/REVIEW.md) and
[QA](docs/engineering/QA.md) are distinct from a green build and human merge.

See [local Docker and worktree operations](docs/engineering/LOCAL_TOOLING.md) for explicit checkout selection and guarded teardown, and [canonical verification](docs/engineering/BUILD.md) for build lanes and evidence.
