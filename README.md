# Fight Symfony Starter

[Land closeout](planning/CONVENTIONS.md#publication-closeout) owns accepted TASK/current-doc closure, exact live
PR validation and eligible owned local Git/Docker/storage retirement. Human merge remains separate, without a
tracked pending-merge queue or recurring post-merge planning chore. Historical evidence stays; planning is offline.

Public Symfony starter for Fight Common and Fight AccessControl. Source visibility does not imply a release,
Packagist publication, template enablement, or create-project distribution.

## Local development

```sh
./bin/prepare                      # Explicit startup, locked install and readiness checks
./bin/phpunit --testsuite Unit     # Focused iteration, not the complete gate
./bin/build
```

The application is available at http://127.0.0.1:18083/ while the Compose stack is running. `./bin/build` is the
noninteractive completion gate used by GitHub Actions. `planning/CONVENTIONS.md` defines the planning structure,
`planning/README.md` names the local planning authority, while `planning/tickets/BOARD.md` gives the current
human decision and TASK execution order. New work follows EPIC → TICKET → TASK; preserved legacy records retain
their original authority. The planning lifecycle is active; a future replacement for tracked planning is not
implemented. Read [Architecture](ARCHITECTURE.md), [Foundation](planning/FOUNDATION.md), and
[engineering guidance](docs/engineering/STANDARDS.md). Shared Pi skills use the local
[project context](docs/engineering/PROJECT_CONTEXT.md), with no copied suite or required Jev enrollment.

Prerequisites: Docker with Compose v2 (`up --wait` support), Bash, host Python 3.9+ and Git; no host PHP or Composer.
On native Linux, first select your non-root `APP_UID`/`APP_GID` as described in
[Build guidance](docs/engineering/BUILD.md#preparation-and-isolation) so container writes match the checkout owner.
`./bin/prepare` is explicit and noninteractive: it runs `./bin/up`, installs the existing Composer lock, then runs
`./bin/doctor` to check actual CLI/FPM, extensions, Xdebug coverage mode and Composer platform requirements.
No dependency update or runtime fallback is performed. `./bin/up` pulls the pinned PHP build base, builds the two
services and recreates them in the background, waiting for FPM process health. Use `./bin/up --logs` to follow logs,
`./bin/doctor` to inspect an already-prepared service without installing anything, and `./bin/down` to stop only the
selected stack, preserving volumes. All preparation steps propagate failure. See
[Build guidance](docs/engineering/BUILD.md#preparation-and-isolation) for worktrees, resources and diagnosis.

### PHP security rebuild

FPM and the CLI build use PHP **8.5.12 Bookworm**, pinned by exact tag and immutable multi-platform manifest.
This fixes CVE-2026-109618 and CVE-2026-109619. The separate
[PHP October 23 precaution](https://www.php.net/archive/2026.php#2026-10-23-1),
`session.upload_progress.enabled=0`, is loaded from INI before request parsing; it is not a claim that 8.5.12
fixes every session-related issue. The FPM image includes this INI and Compose mounts the checkout's copy.

Before rebuilding, inspect `docker compose config` and `docker compose ps -a`: verify the project name, source
mounts, images and port 18083 belong to this checkout. In a worktree, set a unique `COMPOSE_PROJECT_NAME` and
use that same value for every wrapper, including shutdown. Set a free `HTTP_PORT` (default 18083) for concurrent
preparation. The wrappers refuse foreign project mounts, unknown network ownership and occupied HTTP ports before
startup mutation. Do not bypass that refusal or stop another checkout's services. This is minimal preparation
isolation, not the full WF-002 topology.

```sh
# With the intended checkout/project selected and its HTTP port free:
./bin/down                         # Stops only that project; does not remove volumes
./bin/up                           # Pulls pinned bases, builds, recreates all FPM workers
./bin/exec php -v
./bin/exec php-fpm -i | grep -E 'PHP Version|session.upload_progress.enabled'
./bin/composer install --no-interaction --prefer-dist --no-progress
./bin/doctor                       # Checks real CLI/FPM, extensions, coverage mode and platform
./bin/build
```

Require actual FPM/CLI PHP 8.5.12 and `session.upload_progress.enabled => Off => Off` in the FPM output;
inspect `docker compose images` for the running image identity. A container restart alone does not adopt a new
image. Do not serve requests using an old container while preparing its replacement. Unavailable pinned bases
must fail preparation: restore registry access rather than removing the digest, skipping the rebuild or falling
back to cached floating tags. Composer requires PHP >=8.5.12 and simulates 8.5.12 for dependency resolution;
that metadata alone is not runtime proof.

`./bin/build` uses the already-running, checkout-owned `api` service; it never builds/pulls images or installs
packages. Use explicit preparation to adopt the pinned image and locked dependencies. A failed base resolution
is fatal, not permission to use an older image. Later PHP security updates require a deliberate tag/digest and
Composer-platform change, not an update-on-start mechanism.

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
Use Node.js 24 and install the locked Composer dependencies with `./bin/prepare` before building. Place the
unmodified archive at `var/cache/account-pack/fight-react-0.1.0.tgz`, then run from the Symfony checkout:

```sh
node assets/verify-pack.mjs
(cd assets && npm ci --cache ../var/cache/npm && npm run build)
```

The asset build verifies the archive again, checks public TypeScript exports and writes JavaScript, CSS and the
Fight mark and favicon to `public/dist/`. The SVGs come unchanged from the installed Fight Common package’s
[identity assets](https://github.com/johnnickell/fight-common/blob/v1.5.1/docs/identity.md) (MIT, copyright 2026
John Nickell). The build includes its license as `public/dist/fight-identity-LICENSE.txt`. Open `/` on the
running checkout to see the Symfony workspace. Twig serves the HTML and only same-origin scripts, styles and
requests are allowed. Use this checkout's approved local HTTPS origin for account
journeys; the loopback HTTP port is for credential-free smoke tests only. Before using credentials, verify that
HTTPS serves this checkout’s Symfony shell and that `GET /api/v1/auth/csrf` succeeds without a certificate bypass.

Extend the workspace in `assets/app.tsx`. It owns the routes, URL options and permission-based link visibility.
`assets/workspace-frame.tsx` presents open groups in a desktop rail and a keyboard-accessible drawer on narrow
screens. Sign-in, activation and reset use the simpler shared layout. The frame uses public shared controls;
`assets/brand.css` owns Symfony’s layout and palette. Users, Roles and Permissions use the pack's no-search table
policies. A separate host-owned table can enable `search` on its `TablePolicy` and use `useTableLocation` and
`TableSearch` with a host query that filters before paging. Never put credentials in URL options.

### Optional account storage for local development

The local account backend uses a separate MySQL connection and a project-only Mailpit instance. Neither service
publishes host ports. The `account` Compose profile is opt-in and does not run as part of the shell's normal boot.
Provision once per checkout from the exact selected repository. Keep the password files with the database volume;
never replace them to recover a failed startup. Use synthetic data only.

```sh
# First setup only, with both password files absent. No credentials are printed.
(umask 077; set -C; mkdir -p var/account/admin &&
  test ! -e var/account/admin/mysql-root && test ! -e var/account/mysql-app &&
  openssl rand -hex 32 > var/account/admin/mysql-root &&
  openssl rand -hex 32 > var/account/mysql-app)
./bin/up     # For a linked checkout, use ./bin/up --worktree "$PWD".
./bin/runtime docker compose --profile account up --detach --wait database mailpit
./bin/console doctrine:migrations:migrate --no-interaction
```

The `dev` migration command targets the named `account` database, not the existing default connection. The
migrations create restricted audit, User identity, refresh-session, Role/Permission catalog, password-reset and
activation storage. Session credentials are represented only by one-way digests, including rotation history.
Activation and reset grants retain their digests and keep recoverable delivery material encrypted until a terminal
outcome or cancellation. Activation history also retains each generation's origin. There is no audit read route.
Migrations refuse to guess the owners of existing sessions or the definitions behind
pre-existing Role assignments.

Mailpit captures local SMTP only. Its configured `--ignore-duplicate-ids` flag suppresses repeats of a delivery
while its stable Message-ID is still in the catcher. The provider uses `APP_ORIGIN` for credential links; set it
only to your verified checkout-owned HTTPS origin before using account journeys. Invitation and reset encryption
use separate contexts and the checkout's private `var/account/delivery.key` (32 random bytes as 64 lowercase hex
characters). Generate it once before using delivery, keep it alongside local data, and never print or replace it to
retry. Once configured, run `./bin/console app:account:deliver --no-interaction` in `dev` to process one batch.
It reads up to 25 expired and 25 due entries per kind (invitation or reset). The worker dispatches work, not new
invitations. Its count reports dispatches, not successful deliveries. A temporary failure leaves the committed
record and package retry schedule intact; another batch acts only on work eligible at that time. Check persisted
status after an interrupted batch before retrying. This is a manual, local-only worker, not a scheduler.

### Local account API

Export the private OpenAPI 3.1 document from the prepared checkout:

```sh
mkdir -p var/reports
./bin/exec php scripts/account-openapi.php > var/reports/account-openapi.json.tmp &&
  mv var/reports/account-openapi.json.tmp var/reports/account-openapi.json
```

The export uses Symfony’s dev route collection for methods and paths, the local account wire descriptions for
inputs and responses, and the installed AccessControl schema carriers for reused types. It is not served over
HTTP. The public `GET /api/v1/validations/{formName}` route returns only the five packed forms’ shape rules.

In `dev` only, Symfony serves login, activation, password reset and password-change forms and endpoints, along
with CSRF bootstrap, `GET /api/v1/me`, session refresh and logout. Separately authorized users can list or revoke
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

Create three independent keys per checkout. Keep them private; do not print them.

```sh
(umask 077; set -C; mkdir -p var/account &&
  test ! -e var/account/csrf.key && test ! -e var/account/auth.key && test ! -e var/account/access.key &&
  openssl rand -hex 32 > var/account/csrf.key &&
  openssl rand -hex 32 > var/account/auth.key &&
  openssl rand -hex 32 > var/account/access.key)
```

If `csrf.key` already exists, keep it and provision only the missing independent files. `APP_ORIGIN` must be
this checkout's exact verified HTTPS origin. Symfony rejects forwarded scheme/host headers on account requests;
setting `APP_ORIGIN` alone does not make an HTTP proxy connection trustworthy. Protected routes verify the
signed access credential and read current session and permission state. Use Logout for the current session.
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

After migrating the local account database and creating its delivery key, write one synthetic email address to
`var/account/first-admin` with mode `0600`. From this checkout run
`./bin/console app:account:bootstrap --confirm --no-interaction` in `dev`. The CLI reserves that exact canonical
address for this database, installs the scoped managed roles and permissions, and verifies the saved invitation,
assignment and corresponding audit records. It never sets a password or sends the invitation itself. Run the
separate delivery worker only when `APP_ORIGIN` identifies a verified checkout-owned HTTPS origin.

If bootstrap is interrupted, keep the same configured address and rerun the command to reconcile committed work.
A different address or an unrelated existing account cannot take over the reservation. Bootstrap does not issue
another grant or restore authority if the completed account later changes; recovery from a lapsed invitation needs
its own admitted path. The reserved identity cannot become active before bootstrap completion. The activation
route is implemented, but the browser journey still requires a verified checkout-owned HTTPS origin.
Ordinary `./bin/down` in the primary checkout preserves the account volume; deleting a volume is a separate operation.

## Quality gate

Fight Common and Fight AccessControl use released `^1.4` and `^0.11` Composer constraints, respectively.
Installing AccessControl does not itself expose its capabilities as application endpoints. After explicit preparation,
`./bin/build` validates planning on the host, then runs named, fail-fast PHP phases in Compose `api`: runtime/locked
dependency readiness, strict Composer validation and platform requirements, PHP syntax, the installed `FightCommon`
PHPCS standard, PHPStan, both Deptrac checks, Rector dry-run, exact Unit coverage, and Integration and Functional
journeys. Each suite runs once; Unit evidence remains at `var/reports/coverage/unit/clover.xml` after the gate.
Hosted CI explicitly prepares and uses this same gate against the source head, not a parallel pipeline.

The Symfony adapter boundary lives under `src/Adapter/`. `public/index.php` wraps `App\Adapter\Kernel` with
`AccountWebKernel`, which keeps Fight Common's JSON middleware for non-account requests.
Shared providers are registered by capability under `config/common/`; messaging and templating compiler-pass proof
is test-owned, and production has no event-sourcing infrastructure. [Build guidance](docs/engineering/BUILD.md)
documents preparation, phases, durable Unit evidence and failure diagnosis; [Scratch](docs/engineering/SCRATCH.md) owns categorized
ignored evidence and reversible legacy relocation. Independent [Review](docs/engineering/REVIEW.md) and
[QA](docs/engineering/QA.md) are distinct from a green build and human merge.

See [local Docker, worktree and build-cache operations](docs/engineering/LOCAL_TOOLING.md) for explicit main/worktree selection, guarded teardown and fresh versus reused gate evidence.
