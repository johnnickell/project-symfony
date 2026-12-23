# Canonical verification

`./bin/build` is the sole complete local gate and the command used by hosted CI. Focused wrappers shorten
iteration; they do not replace it. A successful gate is not independent Review, QA, publication or merge.

## Choose the verification lane

- For work limited to known planning records and generated Markdown views, run `./bin/build` before any
  application setup. With Agent OS API 1 `verification-selection`, the gate checks the complete comparison
  from the merge base with `origin/develop`, including staged, unstaged and untracked inputs. Keep the local
  comparison ref current; the gate does not fetch. For a different delivery base, run `./bin/build --force`.
- If the comparison proves only eligible planning paths changed, the gate runs the read-only planning
  validator and Git whitespace checks. It does not start Docker, install dependencies, prepare a database,
  enroll ingress, touch the application build cache or run application checks. Planning instructions,
  templates, executable tools and unknown paths are not eligible.
- Mixed changes, missing or shallow history, unverified paths or a tooling pair without shared selection
  select the full lane. The older pair still runs the checks it supports; install/select a verified capable
  Agent OS pair to recover automatic selection. Prepare the application once if it is needed and not already
  ready. The local full lane may reuse a qualifying application receipt; `./bin/build --force` always runs
  fresh application checks. Neither a planning-only pass nor reuse means the suites executed.

Hosted Build checks out the exact event head with full history. For a PR it compares the complete change from
its merge base with the event's target commit; for a push it uses the previous tip only when it is the verified
comparison base. The same gate chooses the lane once. Hosted full verification runs the installed file-guard
smoke before preparing the application and uploads the Unit-only Clover report on success. Planning-only
verification skips the Docker smoke, application preparation, application checks and Unit upload. See
[Agent OS host tooling](LOCAL_TOOLING.md#agent-os-host-tooling) for setup and retries.

## Preparation and isolation

For a TASK bound to `fight-project`, follow [managed TASK startup](LOCAL_TOOLING.md#managed-task-startup).
From the assigned checkout, run `./bin/build` after the bound `up` reports readiness. The gate and focused
wrappers use the same checkout through the supplier's `exec` and `output` commands. If the app command cannot
verify the selection, stop; do not use standalone preparation. Planning-only work stays offline on either path.

For standalone and hosted full application verification use repository-owned wrappers, not host PHP/Composer
or a sibling vendor directory:

```sh
if [ ! -e .env ]; then cp -n .env.example .env; fi
./bin/prepare --gate-only          # Prepare the gate without the browser stack
./bin/doctor                       # Readiness only; no install or rebuild
./bin/phpunit --testsuite Unit --coverage-clover var/reports/coverage/unit/clover.xml
./bin/coverage                     # Inspect that focused Unit report
./bin/build                        # Canonical run; no need for the focused pass first
```

Prerequisites: Docker Compose supporting `up --wait`, Bash, Git and the verified [Agent OS host tooling](LOCAL_TOOLING.md#agent-os-host-tooling).
The host steps need neither system PHP, Composer nor Python. `./bin/prepare --gate-only` starts only the
checkout-owned `api`, waits for its FastCGI ping, and installs the Composer lock with dev tools and allowed plugins.
Hosted CI must verify its exact installed tooling pair before using the same preparation and gate. `./bin/prepare` without the flag starts the [local HTTPS stack](LOCAL_ACCOUNT.md#prepare-the-account-services)
and requires the retained UI archive. Neither path runs `composer update` or shares vendor files.

Both run `./bin/doctor`: actual container CLI/FPM PHP 8.5.14, session upload progress Off in both, required extensions,
active Xdebug coverage mode, installed autoload, package versions and provenance against the lock, and real
platform requirements. This is readiness evidence, not a Unit coverage verdict.

Managed preparation uses the UID and GID supplied by `fight-project` for PHP and asset writers. No manual ID
exports are needed; the PHP image uses those IDs for its non-root `systemuser`. For standalone preparation
on native Linux, export `APP_UID="$(id -u)" APP_GID="$(id -g)"` and retain them for every wrapper in that
session. Standalone IDs must be positive and available in the base image; the defaults remain `1000:1000`
for Docker Desktop file sharing. Hosted preparation selects and logs the runner's IDs and checkout ownership
before building. Do not assume macOS file sharing proves native Linux bind access. Existing root/foreign-owned
mutable files need their owner's recovery; do not broadly chmod/chown a checkout or run Composer as root.

For separate steps use the same commands. The PHP service is `api`; `./bin/exec` executes there without
starting services. Use `./bin/runtime docker compose logs --follow` for logs. Follow
[local tooling](LOCAL_TOOLING.md) for explicit main/worktree selection and guarded removal. Existing project
containers must carry this checkout's ownership label and exact source mount; networks/volumes must have
matching native ownership and no foreign consumers. Unknown legacy resources remain held for their owner.

For an existing standalone linked worktree, follow these steps on its original compatible repository revision
and installation. Only the full developer stack publishes HTTPS on this checkout's loopback `HTTPS_PORT`. Inspect the mapping
with `./bin/runtime docker compose ps`. The wrapper chooses the checkout and config files. Do not broadly
change permissions on a private/shared checkout.

Each checkout binds only its own root at `/app`. In managed work, the supplier's `runtime_output` holds the Symfony
`vendor/` and `var/` mounts under `symfony/`. Standalone and hosted operations keep the same container paths, backed
by the checkout itself. Do not share dependencies, caches or reports between environments or run concurrent writers.
Composer's explicit `COMPOSER_ROOT_VERSION=dev-develop` avoids root-version Git discovery: a linked worktree's
host `.git` pointer need not resolve in the container. Git/planning commands stay on the host; never mount the
common Git directory or add wildcard safe-directory trust to make them work inside the service. The image's
existing safe-directory entry remains scoped to `/app` only. Gate-only preparation does not start any database,
worker or browser-facing listener.

### Failure diagnosis

**Managed TASK:** use `status` and `logs` on the [original bound selection](LOCAL_TOOLING.md#managed-task-startup)
for missing services, preparation failures, or unhealthy FPM. Fix the reported problem in that checkout only.
If setup or an image rebuild is needed (including missing Xdebug coverage capability), repeat the bound `up`.
After readiness, use `./bin/doctor` to check PHP and coverage capability before retrying the gate. If the
selection or ownership is unclear, stop and reconcile it. Do not use `bin/runtime docker`, `bin/prepare` or
`bin/up` as a recovery path.

**Standalone or hosted:** for missing services, use `./bin/runtime docker compose ps -a` and logs, then run the
appropriate `./bin/prepare` mode above. For unhealthy FPM, inspect `./bin/runtime docker compose logs api`.
For missing coverage capability, rebuild through preparation with `XDEBUG_MODE=coverage`, then rerun
`./bin/doctor`. Historical standalone work stays on its original compatible revision and installation.

**Either path:** the gate, `./bin/exec` and `./bin/doctor` never start services.

- Project/mount/network refusal: inspect exact registration and resource ownership. Leave ambiguous resources
  for their owner. Choose an unused `HTTPS_PORT`; never stop another checkout to recover a port.
- Pinned-base/pull/build failure: restore registry or network access and retry preparation through the owning
  path above. Never remove the digest or fall back to an older PHP image.
- HTTPS permission errors: inspect checkout directory/public-file permissions for Nginx workers. Recreate an owned
  disposable checkout with ordinary permissions rather than changing private/shared source permissions blindly.
- Composer/install/platform failure: inspect the first failing package/extension or filesystem permission. Preserve
  `composer.lock`; do not use update, ignore-platform flags or sibling dependencies as recovery. Missing/mismatched
  installed dependencies require explicit preparation before retrying the gate.
- Unit failure: diagnose with the focused Unit command above. Missing or malformed Unit evidence cannot pass.
- A named `[build] FAIL` stops immediately with the command's nonzero status. Read the preceding tool output;
  later phases have not run. A retained report from an earlier/failed run is not a new successful verdict.

## Canonical phases

`bin/build` runs offline, read-only planning once on the managed host CLI. The full lane uses the checkout-local
lock and can reuse qualifying application evidence under [local tooling](LOCAL_TOOLING.md). `--force` invalidates
it. On a miss the application gate invokes `scripts/build.php` through guarded `./bin/exec` in the prepared
`api` service. PHP runs these named, fail-fast phases with streamed tool output:

1. Prepared runtime and locked dependencies (the same capability inspection used by doctor).
2. Strict, noninteractive Composer validation, then actual platform requirements.
3. PHP syntax for `config/`, `public/`, `scripts/` and `src/`.
4. Symfony test kernel boot, using the direct diagnostic below.
5. Installed Fight Common PHPCS, PHPStan without progress, Deptrac with fail-on-uncovered/report-uncovered/
   report-skipped, then Deptrac unassigned without cache.
6. Rector dry-run for `src/` and `tests/`, without progress.
7. Unit once, generating a fresh distinct Clover artifact; exact Unit coverage validation.
8. Integration once, then Functional once, both without coverage so they cannot overwrite Unit evidence.

All three suites retain `--fail-on-skipped --fail-on-notice --fail-on-warning`. No focused wrapper is called to
add a second suite pass. Caches live in `var/cache/<tool>`; reports live in `var/reports/`. The gate performs no
image build/pull, dependency installation/update or implicit preparation. T-00010 replaces only T-00007's
per-build ephemeral-image/install mechanics and shared Clover overwrite behavior, not its checks or stronger
coverage contract. The historical completion records remain unchanged.

## Symfony boot diagnostic and retained contracts

Run the gate's boot diagnostic by itself in the prepared PHP service:

```sh
./bin/exec php scripts/check-test-kernel.php
```

Expect exit `0` and `Non-debug Symfony test kernel booted: kernel.environment=test`. The diagnostic constructs
and boots the bare Kernel with `test` and debug off, regardless of the service's `APP_ENV` and `APP_DEBUG`
defaults. It reads the parameter from that Kernel's running container, not the separate inspection builder
used by `debug:container`. The gate prints the diagnostic's output and stops on a nonzero exit. A boot or
parameter lookup error reports the exception type; a wrong value reports the expected setting without dumping
the container. Inspect the `test` configuration and cached container when troubleshooting. This is not a `dev`
or `prod` smoke test, a forced cache rebuild, or a web request.

This replaces only `KernelBootTest`'s successful boot and environment assertion for the non-debug `test`
Kernel. It does not supersede the existing Unit-only coverage or the behavioral journeys retained under
[T-00003](../../planning/tickets/00003-TICKET.md) and [T-00007](../../planning/tickets/00007-TICKET.md):

- **Unit:** Keep owned adapter behavior here, including configured homepage presentation and rendering failures,
  and the compiler pass that makes only the intended lazy messaging services public. The account adapter units
  protect their existing mapping, admission, storage and delivery contracts without starting account services.
- **Integration:** Keep the debug `test` Kernel journeys that exercise real synchronous command/query filters and
  handlers, event subscribers, serialized in-memory command/event dispatch, and template helper registration
  against the configured engine. Successful boot alone proves none of these outcomes.
- **Functional:** Keep homepage routing and escaped HTML, direct account-shell entry, and the web factory's
  account admission. Check JSON decoding and the JSend response separately with the web middleware around an
  explicitly booted test Kernel. The bare console Kernel does not use
  that front-controller middleware. These in-process requests do not prove a browser or FPM journey.

## Coverage evidence

The canonical Unit run explicitly writes `var/reports/coverage/unit/clover.xml` in the PHP service, removing that
path first so stale output cannot satisfy the check. `./bin/coverage` and the gate's coverage phase inspect that
exact path. On the host it is under `<runtime_output>/symfony/` for managed work and under the checkout for
standalone and hosted work. Copy required managed evidence out before retirement. PHPUnit's shared configuration no longer writes a report for arbitrary suite selections; a
focused Unit run must request the path explicitly as above. Do not write combined-suite coverage to the Unit path.

Xdebug supplies coverage; PHPUnit retains `requireCoverageMetadata`, `includeUncoveredFiles`, and production
`src/` excluding only `src/Adapter/Kernel.php`. `scripts/check-coverage.php` requires exact covered/total statement
equality and rejects production ignore annotations, missing/malformed reports and contradictory metrics. No
combined-suite coverage can satisfy this Unit-only contract. Meaningful assertions and all retained journeys
remain required; do not manufacture tests or exclusions to obtain 100%.

## Long noninteractive gate

Use the detached protocol in root AGENTS.md, choosing a fresh task/run-specific screen name and temporary paths:

```sh
screen -dmS <task>-build /bin/zsh -lc './bin/build > /private/tmp/<task>-build.log 2>&1; print -r -- $? > /private/tmp/<task>-build.exit'
```

These are placeholders: substitute a unique owned run before execution. Confirm no previous exit file can be
mistaken for this run. Inspect progress/logs and require the exit file to contain `0`; a foreground timeout, empty
log or live process is not a build result. Retain owned logs/exits under `.runs/tasks/<TASK-ID>/runs/<run-id>/`.
Do not stop unrelated sessions or treat interrupted builds as success. Avoid concurrent gates/cache/report users.

Before commit/PR, refresh authorized planning views with `./bin/planning-check --write`, run the read-only checker,
`git diff --check`, and the selected gate on the final tree. Inspect owned diffs, actual checks, warnings, omissions
and source stability. When application checks ran, record counts and the Unit denominator/driver; do not hide
unexpected lock changes from installation.

Hosted CI uses the same selector in the required `Build`/`build` job. For PRs it uses the literal source head
and target SHA from the GitHub event, with enough Git history to compare the full PR. It never compares only the
latest commit or uses the synthetic merge as the tested head. Push runs compare the event's previous SHA to the
tested SHA; unverified comparisons run full. Only a passing planning-only lane omits `.env` setup,
`./bin/prepare --gate-only` and Unit upload. The full lane prepares `api`, runs fresh application checks, and
must retain the Unit XML. Source-head proof does not assert merge-candidate compatibility. Local and hosted results are
distinct: preserve accepted clean-clone/exact-head requirements, record actual run URL/event/tested OID, and never
substitute local success or workflow presence for required hosted proof.
