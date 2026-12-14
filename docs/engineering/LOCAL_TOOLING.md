# Local Docker, worktrees and build evidence

Use these commands when preparing, validating or retiring this repository. Runtime wrappers require Git, Docker
Compose with `up --wait` support, and normal dependency access. Local HTTPS also uses OpenSSL and curl. `bin/runtime`
selects a pinned PHP 8.5.8 CLI for macOS or Linux (arm64 or x86_64), verifies the download against its platform SHA-256,
and caches it in this repository's Git common directory. Run `sh scripts/runtime-php --version` to prepare or inspect
it before Docker starts. Without that cache, restore download access rather than using system PHP. Python 3.9+ is
still needed for build, planning and `bin/ingress`, not the PHP runtime wrappers. Worktrunk is needed only for
guarded source removal. Finish uses `wt hook show --format=json` to qualify effective hooks. Runtime-free fixture removal also needs `wt remove --foreground --format=json --yes`.

## Select the checkout

`bin/up` and `bin/down` without a selector always operate on the canonical main checkout. From an isolated
registered worktree, explicitly select it for lifecycle commands. Tooling, Composer and focused wrappers inside
that worktree select it automatically. The wrapper selects its Compose files. `COMPOSE_PROJECT_NAME` is an
optional explicit resource-name override, not a checkout selector; use it consistently for all wrappers.

```sh
./bin/up                                      # Main stack
./bin/down                                    # Main down, data and keys retained
./bin/up --worktree /absolute/registered/path  # One isolated stack
./bin/up --worktree /absolute/registered/path --logs  # Follow after readiness
./bin/down --worktree /absolute/registered/path  # Worktree down, data and keys retained
```

Git registrations resolve paths, branches and unambiguous short names. Main defaults to `project-symfony`,
regardless of branch or directory name. A linked worktree keeps `symfony-` plus the first 12 lowercase hex
characters of SHA-256 of its canonical absolute path. Set `HTTPS_PORT` explicitly for simultaneous checkouts.
Inspect the actual loopback port with `./bin/runtime docker compose ps`. See [local account setup](LOCAL_ACCOUNT.md)
for pinned dependencies, migration, private services and explicit trust. Startup never imports data, DNS or
trust from main.

From the selected isolated checkout prepare dependencies/runtime with:

```sh
./bin/prepare
./bin/build
./bin/build --force                           # Deliberate fresh application gate
./bin/exec php --version
./bin/runtime inspect
```

Plain `up` returns after readiness. Add `--logs` to follow the selected project's logs only after successful
startup. Ctrl+C stops following, not the stack. `--logs` cannot be combined with `--build-only` or `--gate-only`.
`bin/up --worktree PATH --build-only` builds images without starting the stack. This repository's tooling
service is `api`. Composer/quality commands retain the local project's dependency and coverage policy.
Main and worktrees have separate images, networks, source mounts and generated output. Before upgrading a running
three-network stack, use ordinary `down` to retire its old support network while preserving volumes and keys. Then
use `up` for the two-network stack. Composer retains its explicit root version; Git/planning commands remain on the
host and no common Git metadata is mounted into this project's service.

## Worktree layout support

Resolve canonical main from Git's primary registration and common directory, even when starting in a linked
subdirectory. New isolated work uses `<main-parent>/.worktrees/<main-basename>/source/<slug>/`. With the installed
provider, `.config/fight-worktree-layout` selects `sibling-v1` for fresh allocation. Reuse an existing authorized
registration at its exact path. Use `--checkout /absolute/registered/path` for an existing checkout when selecting
Work, Build or Sync; carry that selection into Land. If the provider cannot select the sibling layout, stop and
qualify its support rather than falling back to main or moving a registered checkout.

For a sibling worktree, generated Compose support files use the neighboring `runtime/<compose-project>/`.
Keep the locator, private override and teardown scratch there. The service binds its own checkout and specific
owned paths, never the shared `.worktrees` parent or canonical main. Application installs, assets, keys, caches
and reports stay checkout-local; the layout does not move a main database or change any application paths.

Existing source under main's `.runs/worktrees/` and generated state under main's `var/worktrees/` stay in place.
Readers also check the historical `.runs/compose/` registry. Resume one existing location only when it is exact;
competing locations, aliases and unqualified contents hold cleanup. Removing the allocation declaration changes
only the default for future checkouts. It does not move existing source, locators or Compose state.

Coordination, locks, task handoffs and independent reports remain under canonical main's ignored `.runs/`.
Use project, TASK, run and revision to identify work across sessions; do not put local host paths in PR evidence.

## Adopt the main project name

From main, inspect both names before starting. Copy the exact former `symfony-…` name from the startup error
or your existing Docker inventory; replace `symfony-OLD_HASH` below with that value.

```sh
old=symfony-OLD_HASH
COMPOSE_PROJECT_NAME="$old" ./bin/runtime inspect
COMPOSE_PROJECT_NAME=project-symfony ./bin/runtime inspect
```

If the former name still has an account database volume, full startup and wrapped Compose service starts under
the new default stop before choosing a database, even when both volumes exist. Inspection and tooling such as
`./bin/exec` still work on an owned running stack. Compose does not move volumes. To keep using a verified old
stack, keep its original keys and origin and use `COMPOSE_PROJECT_NAME="$old"` for every wrapper (for example,
`COMPOSE_PROJECT_NAME="$old" ./bin/up`). Inspecting either name does not start it or change its data. A refusal
for unknown or foreign ownership is a reason to stop, not to bypass the wrapper.

Switch only after explicitly reconciling the two projects' data, keys and origin binding. Keep both sets of
state intact until you know which data you need; do not delete a volume, key or binding to get past a refusal.
The default hostname changes to `project-symfony.localhost`. After a deliberate switch, use the exact HTTPS
origin printed by startup and [verify the certificate and browser trust](LOCAL_ACCOUNT.md#check-readiness-before-using-any-credentials)
for that hostname before using credentials. Trust in the old leaf and links for the old origin do not transfer.

## Two caches with different lifetimes

Docker's ordinary shared builder retains downloaded layers and build cache across worktrees. Lifecycle down
never runs a machine-wide prune, clears a shared builder or force-removes an immutable image ID. Ordinary down
removes only the project's containers and private networks; it retains images and named volumes for restart.
Unknown resource labels and foreign consumers, including stopped containers, hold teardown.

If an older local image lacks a checkout label, its existing container may be the only proof of ownership.
`bin/down` and lifecycle commands through `bin/runtime docker compose` refuse to remove or replace those
containers. While they still exist, run the exact `up --worktree PATH --build-only` command printed by the wrapper (including the project
name). It rebuilds both tags with checkout labels without restarting services or changing keys or data. Then
retry `down` or the original command. Gate-only preparation builds only `api`, so it does not replace this
upgrade for both tags. An unlabeled tag without a matching container, including a legacy build-only tag, is
still unresolved: retain it and inspect its provenance. A matching project name or locator is not proof.

A normal `bin/build` first runs offline planning validation freshly. The checkout-local `var/build.json` points
to the original successful full-gate receipt and log under ignored `.runs/build/`. Reuse requires identical
source, installed dependencies/lockfile, governing instructions and generated artifacts, plus unchanged
original evidence. Database contents/schema/identity, containers, runtime tools and inherited environment
values are not fingerprinted or queried for cache reuse. Docker inspect mount entries are
ordered by their unique container destination before hashing; their full contents remain covered, as do
container IDs, start times, images and configuration. Equivalent map enumeration order is not runtime drift. Ordinary planning record Markdown is
excluded from application inputs; planning conventions, agent instructions, ADRs, templates and executable
planning inputs remain covered. Symlink targets and bytes/modes are covered. Missing, changed or unreadable
evidence cannot qualify a hit. Concurrent builds refuse the same checkout's lock.

A cache hit skips build preparation, including dependency installation/update and image builds.
On a miss, configured preparation runs first and its resulting dependency contents become the gate inputs.
A miss executes the entire existing gate and reports its reason and original exit. `--force` invalidates the
pointer before fresh execution; failures never publish a success. Changing Pi roles or recreating runtime
services does not invalidate an otherwise qualifying receipt. Old cache formats require one fresh build.
Report fresh planning separately from the named original application receipt; a cache hit does not provide
independent Review/QA acceptance or permit publication/merge by itself.

The selected runtime directory contains generated Compose configuration and a locator, not a second resource
inventory or a worker/PID admission ledger. Application boot never depends on `.runs/`.
Keep evidence while consumed; record final results in the existing work record/PR before retiring exact owned
scratch and generated output. Preserve unknown/unique data and unrelated sessions. No new TASK record is
required for this explicitly authorized rollout.

## Retire Docker before source

Ordinary `down` is not data disposal. After verifying which worktree owns the state and that it may be lost,
explicitly retire its Docker volumes and image tags using the supported worktree wrapper:

```sh
./bin/down --worktree /absolute/registered/path --volumes
```

This deletes the selected worktree's MySQL, Redis, hub and mail volumes. It does not delete keys, source or
shared images. Never use it for ordinary shutdown. Native ownership checks remain active and image tags must
carry the selected checkout's build label. Upgrade verified older images as described above before retirement.
Do not run overlapping builds and retirement for the same project.

For an explicitly named project, set its exact `COMPOSE_PROJECT_NAME` when invoking `down --volumes`.
Successful explicit retirement clears that alternate project's generated locator and config; ordinary down does
not. The default locator remains until source retirement. Unset `COMPOSE_PROJECT_NAME` before `bin/runtime finish`.
Finish holds source while an alternate locator, checkout-owned Docker resource, default project image tag, or
legacy Compose image with an unresolved owner remains. This includes build-only projects with no containers.
Canonical main must support this runtime identity before that guard
can verify the new resources; retain source if the canonical wrapper is still on the old identity. Do not delete
source with raw Git/rm, force Worktrunk or bypass its hooks.

After required independent acceptance, exact publication verification and durable outcome recording, run from
the canonical safe checkout:

```sh
./bin/runtime finish --worktree /absolute/registered/path   --outcome /absolute/surviving/outcome.md --published-oid FULL_OID   --pr https://github.com/OWNER/REPOSITORY/pull/NUMBER
```

Run finish for a disposable registered `feature/*` worktree directly under the sibling or legacy source root.
Commit and push anything worth keeping, or move it outside the worktree first. Under the feature delivery
contract, local edits, ordinary untracked files and ignored files (including installs) are disposable.

A maintainer can also explicitly finish a registered Codex delivery at the exact path
`~/.codex/worktrees/<workspace>/<origin-repository>/` for the current OS user. The checkout must belong to this
Git common directory and be on its exact `codex/*` branch. It must have no local edits, untracked files (even
ignored ones such as `.env.local`), or Git operation in progress. Save any private files outside the worktree
before retrying. Supply the same-repository PR and its complete published commit; the live origin head must
still match, even for a merged PR. A branch prefix does not qualify an arbitrary path; this
exception does not apply to QA or runtime-free fixtures.

Save the required outcome as a regular file at an
unaliased path outside the worktree, generated config and Git retirement targets. Use the canonical checkout's
`.runs/tasks/<TASK-ID>/runs/<run-id>/` for this evidence, not the worktree's Git administration or local ref
storage. Before stopping Docker or writing runtime config, finish verifies the outcome path, exact registration,
local ref, published OID and live PR. It checks that the same outcome file survives. A ready open PR with the
exact remote head, or a verified merged PR, qualifies; check status does not affect cleanup. The remote PR
branch is never removed.

Finish holds on active consumers, nested independent Git work, path aliases, foreign owners, unsupported entries
and unknown or foreign mounts. It inspects effective pre/post-remove hooks in both canonical and target contexts.
Only absent hooks or the exact repository Docker-down hook in `.config/wt.toml` qualify. Finish uses the same
Docker teardown as `bin/down` before touching source. It checks the exact generated config path before writing
or removing it, even when only an empty directory remains. Unqualified storage or an unrelated consumer holds
teardown writes. Before touching generated config or removing source, finish inspects mounts first. It skips process probes for
containers with disjoint mounts and checks containers that bind a parent directory of the affected path. It holds if an observable reference points into that path, including a
relative argument from the process working directory or a path through a symlink. It also holds if the required
references cannot be inspected. Stop the reported consumer before retrying. Unknown or changed hooks still
hold source after Docker teardown.

On macOS and Linux, finish checks the source tree's metadata and makes one native recursive removal of the
qualified source. Before teardown and before recording a removable start, managed Codex finish checks the linked
Git pointer, index and every tracked path against publication. It reads the actual file bytes or symlink targets,
so a clean `git status` alone is not enough. Removal stays on the filesystem and unlinks symlinks without touching
their targets.
Checks are snapshots, not locks: stop work and consumers before running finish. A native refusal may leave some
source already removed. The error includes escaped native diagnostics, including the refused entry when the OS
reports it. Finish does not clear protections or move partial source to trash. It does not retire Git or config
until source is absent, then removes the exact Git registration, compare-deletes the local ref and retires its
generated config. Verify source, registration, local ref, runtime and config separately.

After a hold, inspect the reported path and state. Reconcile only the named problem, then repeat with the same
original absolute worktree path, OID and PR. If the outcome was rejected, record it at a surviving path before
retrying. Do not recreate the worktree or retry through a branch name. The
existing runtime locator retains the original identity until the final config cleanup. Once source removal has
started, retry requires Docker to still be retired; it will not stop a newly started runtime. Only an admitted
managed Codex retry can have missing tracked entries or a missing `.git` pointer. The original index must still
match publication, and surviving entries must match the published paths, Git modes, and raw file bytes or symlink
targets. If they differ (including bytes changed by a checkout filter), or Git or the source cannot be verified,
finish holds for inspection. If only the exact
empty, owned config directory remains, finish can remove it without inferring or touching a Git ref. A repeat
after complete retirement is harmless. Main, QA refs, fixtures and ordinary down do not use this delivery exception.

## Runtime-free qualification fixtures

An owning qualification caller can pass `runtime_free_fixture=True` to
`scripts/local_tooling/worktrunk.py`'s guarded `remove` with the fixture's canonical primary, exact linked
checkout and expected commit. This is for generated local Git fixtures. The caller must establish ownership.
The guard requires absent remotes, application declarations, runtime settings and project Docker resources,
successful native inventories and absent effective removal hooks. The existing source, ancestry, consumer
and protection checks still apply. Retry only with the original absolute path. Published delivery and
application or QA environments use the Docker-first path above.

## Local QA and shared HTTPS

For a browser check, use the checkout-owned HTTPS origin printed by startup, with its verified certificate.
An optional shared preview is separate and is not an account origin. To prepare it, use a Fight Agent OS
supplier checkout that supports framework previews.

```sh
./bin/ingress certificate --certificate-action setup --supplier "$supplier"
./bin/ingress preview --supplier "$supplier"
```

Operate the shared supplier separately. In Herd mode, render the owned include after certificate setup
and before preview. For a single framework, use `./bin/ingress herd-config --supplier "$supplier"`.
For multiple frameworks, render all consumers together using the supplier's documented command.
Inspect, install, syntax-check and reload the owned Herd include explicitly. See
`docs/engineering/RESOURCE_LIFECYCLE.md` in Fight Agent OS for details.

The framework owns its HTTP service and readiness. Stop this checkout and its gateway together using
`./bin/down --worktree "$PWD"`. Remove its preview leaf explicitly with
`./bin/ingress certificate --certificate-action remove --supplier "$supplier"` after teardown.

## Maintainer ownership

`etc/local-tooling.json` binds local runtime setup, the gate and artifact paths. Update it whenever
those contracts change. `scripts/Runtime` owns PHP selection, Compose operations and guarded removal. The native removal policy came
from Fight Agent OS `scripts/resource_lifecycle` at `cbdf91562b2a5a8afb1c67cb83f24891f52015c5` (2026-11-02).
The runtime and policy port uses no private checkout; `scripts/local_tooling` keeps the separate Python build
and ingress callers and the existing fixture compatibility entry. Changes require explicit
comparison and qualification; no private-path dependency, symlink or automatic synchronization is installed.
Validate these tools directly with native Compose/Worktrunk and normal gates, outside product test suites.

Local development builds set native `BUILDX_NO_DEFAULT_ATTESTATIONS=1` for the build command so cached executable layers retain a stable immutable image identity instead of a timestamped attestation index. Release/publication commands retain their own policy. This does not permit publishing local images.

Use `./bin/runtime docker ps` to list all selected-checkout containers and their published ports, including plain-run tool previews. `docker compose ps` lists Compose services only.

Symfony's debug web and test kernels can both overwrite the ignored `config/reference.php` configuration aid.
It is neither a build input nor a verified output. The gate still fingerprints authored configuration and
verifies the Unit coverage output.

## Automatic local domain registration

The reviewed local Fight installation owns its canonical `var/local-ingress/hosts.json`.
Configure discovery once with that supplier's `bin/local-domain install`, or set
`FIGHT_INGRESS_SUPPLIER` to its absolute checkout path for one invocation. Discovery
uses `fight/local-ingress.json` beneath `XDG_CONFIG_HOME` (default `~/.config`), never
a private author path. DockerProxy is optional; the standard supplier supports its
own loopback front door and scoped DNS. Unenrolled projects retain ordinary startup.

Enroll this app's chosen `local.{domain}` explicitly using the supplier's
`bin/local-domain plan --project-root /absolute/canonical/app --namespace local.example.com
--primary`, then apply the printed plan. `local.example.com` is illustrative; this
starter does not choose a public domain for its users. DNS, trust and project leaf
preparation remain separate explicit operator operations.

When explicitly requested with `bin/up --worktree /exact/path --task TASK-NNNNN`, an enrolled developer can
also update the shared registry and preview. This option applies to build-only preparation without starting a
preview. Ordinary local HTTPS startup does not touch the supplier. Missing supplier, certificate or routing
prerequisites for a requested preview fail clearly. There is no fallback origin, silent CA enrollment, shared
service restart or database import.

`bin/ingress` can use the same discovery pointer when `--supplier` is omitted.
The supplier's local-domain preview/remove operation retires bindings explicitly
before source retirement; `bin/down` stops runtime but retains names for restart.
Project leaves cover the base and one-level wildcard; use explicit certificate
`renew`/`restore` and refresh affected gateways, preserving the shared CA.

This adapter rollout was authorized with Fight Agent OS TASK-00589 on 2026-11-10.
Only local tooling changes; no framework product capability or dependency upgrade.
Validate with native commands and this repository's full gate. Independent acceptance,
publication and live installation remain separate from implementation.
