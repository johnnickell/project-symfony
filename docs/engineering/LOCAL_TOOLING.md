# Local Docker, worktrees and build evidence

Use these commands when preparing, validating or retiring this repository. Runtime wrappers require Git, Docker
Compose with `up --wait` support, and normal dependency access. Local HTTPS also uses OpenSSL and curl.
Planning and archive are offline and do not use Docker. Worktrunk is needed only for
guarded source removal. Finish uses `wt hook show --format=json` to qualify effective hooks. Runtime-free fixture removal also needs `wt remove --foreground --format=json --yes`.

## Agent OS host tooling

Runtime, ingress, planning, archive and the host part of the build use Agent OS's private PHP, separate from
system PHP and the `api` service. To install the workstation launcher, follow the
[Agent OS managed setup](https://github.com/johnnickell/fight-agent-os/blob/8ef3cbda3ba4a5e2d529721d8dc9594ab10c9957/docs/engineering/LOCAL_TOOLING.md#install-and-select-an-exact-provider)
using `install-tooling --managed` and the supplier's verified kit for your platform. This guide shows the
procedure; select the release through Agent OS. Check the active pair and capabilities with:

```sh
"$HOME/.fight-php-tooling/fight-tooling" discover active 1 runtime,ingress,retirement,consumer-recheck,configured-mounts,planning,archive,build,build-workflow
```

This check neither starts Docker nor sets up an ingress route. For automatic build selection also check
`fight-tooling discover active 1 verification-selection` using that same launcher. If the installed pair lacks it,
`./bin/build` reports the missing capability and selects full checks. Use a verified capable Agent OS pair to
restore shared selection; other operations keep their own requirements. Update or roll back the workstation default through
Agent OS. A local invocation selects one pair before dispatch; do not substitute a different pair after a selection
failure. For a qualified separate store, set `FIGHT_TOOLING_STORE` to its absolute path. `FIGHT_TOOLING_PAIR` selects
an installed exact pair, for example when restoring a known installation without changing the workstation default.
New work can use the current compatible default even for an existing checkout. Recording retirement intent binds
that finish and its retries to the exact provider and CLI pair. Retry with the original arguments; if the pair is
missing, restore it from its verified kit. Do not edit the recovery record or switch pairs to get past a hold.
These capability checks apply to standalone recovery, not to managed TASK retirement. Before writing intent
or changing Docker, source, Git or config, standalone `finish` and `finish-qa` require API 1
`host-readers`. Runtime-free fixture removal requires it when removing source. New finishes that remove source
also require `dependency-hard-links`. To check both capabilities, run
`fight-tooling discover active 1 host-readers,dependency-hard-links` with the same launcher.
If an unfinished operation's saved pair lacks `host-readers`, the new caller holds it without changing the
intent. Resume only from a safe checkout of the original compatible caller revision, with the original arguments
and exact recorded pair. If the original caller or pair cannot be restored, retain the remaining state for inspection.
Reading back a completed retirement and ordinary `down` do not add this capability requirement.
The PHP tooling installation does not register the separate HTTPS supplier. Keep its existing discovery and
explicit routing, certificate and trust operations.

The required GitHub **Build** job uses the pinned Agent OS `setup-fight-tooling` action to install tooling into a
private store on its hosted Linux x86-64 runner. Agent OS owns the installer and default stable channel. Keep the
approved exact `FIGHT_TOOLING_KIT` override for the pilot. Without an override the action uses the supplier's
stable channel; if that channel is not promoted, setup stops. The override is one JSON object with exactly these
three string fields from the immutable `johnnickell/fight-agent-os` release:

| Field | Value |
| --- | --- |
| `tag` | Exact public immutable release tag |
| `commit` | Full 40-character commit SHA that the tag resolves to |
| `manifest_sha256` | SHA-256 of the `VERIFY-SHA256SUMS` file bytes |

The action verifies the literal source commit, immutable release, manifest bytes and required assets. It installs
and verifies the exact Linux pair without setting an active default. Ordinary Build is independent: a retry selects
and verifies tooling again from the override or channel offered to that attempt, without looking up a prior
checkpoint. Only jobs that resume previous effects opt into the supplier's linked setup and need `actions: read`.
They must recover the original selection or stop, not switch to independent setup to get past a hold.

Symfony uses the verified launcher's directory as `FIGHT_TOOLING_STORE` and runs `./bin/runtime selection` as a
native smoke check. The [canonical gate selects a lane](BUILD.md#choose-the-verification-lane). The selector
capability is optional: without it, the gate reports why it ran full checks. Before full hosted preparation, the
file-guard smoke checks stopped containers: it allows a disjoint bind and holds exact, parent and alias binds to
a protected file. It does not start a container or exercise source retirement. Planning-only runs skip the smoke
and all application preparation.

For pilot evidence on the exact authorized PR head to `develop`, verify the source revision, action pin, run and
attempt, runner identity, release, pair, provider and PHP CLI identities, native smoke and actual gate lane.
Full Build must also show the file-guard result and Unit-only artifact; planning-only Build must show the skipped
checks and no Unit upload. Local proof and runs at an earlier pin do not qualify this workflow.

## Planned AccessControl rollout

The [planned AccessControl baseline](LOCAL_ACCOUNT.md#planned-accesscontrol-baseline) qualifies Symfony first. The
rollout aligns Docker, `bin/*` and `scripts/*` without replacing native launchers. It also brings host-wide OpenAPI
and named-form validation exports, separate development and production PHP profiles (production for staging), one
scheduler with overlap protection, scalable async Command and Event workers, and authorized post-commit Mercure
notifications. The commands below describe current tooling, not rollout evidence.

## Managed TASK startup

For a TASK already bound to `fight-project`, keep the original checkout and follow the
[installed runbook](https://github.com/johnnickell/fight-agent-os/blob/develop/docs/engineering/PROJECT_ENVIRONMENTS.md).
Use the bound `fight_project` tool in Pi. Do not use standalone commands as a fallback. Existing standalone
operations keep their original commands, data and recovery records.

Symfony uses the supplied Compose selection. Its startup hook prepares private keys and loopback HTTPS
configuration. Composer runs without waiting for FPM or MySQL. Migrations wait for Composer and healthy
MySQL, then check the Console origin before changing the schema. FPM and the optional account worker wait
for migrations. Assets wait for Composer, and the edge waits for healthy FPM and built assets. The readiness
hook checks the HTTPS response and asset bytes at that exact loopback origin before recording it.
`status` and `logs` do not run either hook or enroll a route. [TASK-00042](../../planning/tasks/00042-TASK.md)
owns shared ingress adoption.

Supply the approved React archive before startup. Use the existing checkout cache input, or set
`PROJECT_SYMFONY_ACCOUNT_PACK` to the absolute path of a retained copy outside the checkout, so disposable
QA need not leave a private archive in source. Symfony copies the archive to the selected runtime output;
Compose keeps generated config, keys, installed dependencies and assets there. A checkout-local `.env`, when
present, controls the loopback port; choose a free port when stacks run together. Do not reset missing keys
for a database that already exists.

Main `stop` and `down` preserve data. Isolated `stop` preserves it for restart. Managed `down` treats delivery
and QA storage as disposable but uses different rules for removing their source. See [managed retirement below](#managed-task-retirement).
From the assigned TASK checkout, run `./bin/build`, `./bin/doctor`, `./bin/composer`, `./bin/console` and
`./bin/phpunit` as usual. The wrappers pass the current TASK and exact checkout to the installed `fight-project`
app commands; they do not prepare or select another runtime. For an older allocation that lacks `exec` and
`output`, set `PROJECT_SYMFONY_APP_COMMAND` to the verified app-only `bin/project` and use the original
registration and ingress supplier. Keep all lifecycle calls on the saved executable. Managed main requires an
explicit `--main` for lifecycle; set `PROJECT_SYMFONY_TARGET=--main` for app wrappers from that same primary
checkout. Hosted and standalone main use the standalone path by default. Finish historical linked standalone
work on its original compatible revision. Do not switch a running standalone environment in place.

## Managed TASK retirement

Use the original bound `fight_project down` from outside the assigned checkout. Follow the installed runbook
and [Agent OS TASK-00832](https://github.com/johnnickell/fight-agent-os/blob/develop/planning/tasks/00832-TASK.md).
The shared command tears down only the selected containers, networks, disposable volumes and any verified
route. It then retires the eligible checkout through Worktrunk and removes remaining task settings. Keep Work
and delivery evidence outside the checkout. For published delivery, verify the exact publication and clean
checkout first. Use the exact open PR head or verified merged delivery; an open draft qualifies only under an
explicit cleanup request. Keep the remote branch, main, peers, unpublished work and external/shared resources.

Do not scan the whole engine or require idle peers. Peer mounts, active readers, alias and recursive dependency
scans, and unrelated-container stability checks are not prerequisites for managed published cleanup. The shared
command still checks the selected identity, publication and effective removal hooks. On partial failure, repeat
only the original command on the saved selection; do not run standalone `bin/down`, `finish` or a second remover.
For disposable QA use the exact authorized checkout and revision under the runbook's separate QA rules;
retain unexpected ignored files and do not apply the published delivery exception.

## Select the checkout

The following selection and layout examples describe standalone and hosted operation. Use the original
compatible checkout revision for standalone linked recovery. For managed TASK status or logs, use the bound
command above.

For standalone operations, bare `bin/up` works only from the canonical primary checkout. Bare `bin/down` still selects primary from
any checkout. From an isolated registered worktree, pass the exact path to both commands.
Tooling, Composer and focused wrappers inside
that worktree select it automatically. The wrapper selects its Compose files. `COMPOSE_PROJECT_NAME` is an
optional explicit resource-name override, not a checkout selector; use it consistently for all wrappers.
Enrolled worktrees do not accept this override at browser startup.

```sh
./bin/up                                      # Main stack
./bin/down                                    # Main down, data and keys retained
./bin/up --worktree /absolute/registered/path  # Unenrolled worktree
./bin/up --worktree /absolute/registered/path --task TASK-NNNNN  # Enrolled worktree; use its TASK
./bin/up --worktree /absolute/registered/path --logs  # Follow after readiness (add --task if enrolled)
./bin/down --worktree /absolute/registered/path  # Worktree down, data and keys retained
```

Git registrations resolve paths, branches and unambiguous short names. Main defaults to `project-symfony`,
regardless of branch or directory name. An unenrolled linked worktree uses `symfony-` plus the first 12 lowercase
hex characters of SHA-256 of its canonical absolute path. A new enrolled linked runtime uses Fight's `fight-wt-…`
Compose identity instead. Later wrappers select that project from its native locator, including ordinary down
after a binding is removed. Set `HTTPS_PORT` explicitly for simultaneous unenrolled checkouts. Inspect the actual
loopback port with `./bin/runtime docker compose ps`. See [local account setup](LOCAL_ACCOUNT.md) for pinned
dependencies, migration, private services and explicit trust. Startup never imports data, DNS or trust from main.

For planning-only work start with `./bin/build` before any application setup. When full application
verification is needed, use the selected isolated checkout to prepare its dependencies and runtime:

```sh
./bin/prepare --gate-only
./bin/build
./bin/build --force                           # Deliberate fresh application gate
./bin/exec php --version
./bin/runtime inspect
```

Plain `up` returns after readiness. Add `--logs` to follow the selected project's logs only after successful
startup. Ctrl+C stops following, not the stack. `--logs` cannot be combined with `--build-only` or `--gate-only`.
`bin/up --worktree PATH --build-only` builds images without starting the stack. This repository's tooling
service is `api`. Composer and application commands that need the service environment still use it. For read-only,
container-safe PHP commands such as `bin/coverage`, `bin/exec --portable-php` checks the selected system PHP
first, then an owned running `api`, then a one-off from the pinned build CLI image. The one-off mounts only the
selected checkout read-only, with no network. If the pinned image is absent, prepare the approved image; do not
substitute a different tag. A command's own exit is final; the launcher does not replay it in another runtime.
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

Keep existing source under main's `.runs/worktrees/` and runtime state under `var/worktrees/<compose-project>/`
in place. Fight's historical `.runs/compose/<compose-project>/` is a separate cache, not a locator directory.
If that cache exists, use the exact legacy runtime path even if no runtime directory exists yet. Do not write
runtime configuration in the cache. Symfony finish retires qualified runtime state only; the cache remains
with its owner for separate cleanup. Competing layouts, aliases and misplaced runtime files hold selection.
Removing the allocation declaration changes only future allocations; it does not move existing state.

Main containers that mount the checkout at `/app` hide `/app/.runs/worktrees` behind an empty, read-only
mount. The same mask applies to main's portable one-off PHP container. Isolated worktrees still see their own
source. To adopt this on a running main stack, its owner runs stock `./bin/up` from main with the existing
project identity and verifies that Compose recreated the relevant containers with the read-only mask. Do not
restart main as part of worktree cleanup. The mask controls what main can see; it does not change the configured
host bind. A configured parent bind still holds source retirement even when the visibility check passes.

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
For unenrolled main, the default hostname changes to `project-symfony.localhost`. Enrolled main keeps its Fight
hostname. After a deliberate switch, use the exact HTTPS origin printed by startup and
[verify the certificate and browser trust](LOCAL_ACCOUNT.md#check-readiness-before-using-any-credentials) before
using credentials. Trust in the old leaf and links for the old origin do not transfer to a different hostname.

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

A normal `bin/build` runs offline planning validation freshly. A proved planning-only result checks whitespace
without creating an application lock, writing a receipt or changing the application cache. The full gate uses
`var/build.json` and `var/build.lock` in the selected application state. Managed work gets that state, the
installed dependencies and exact Unit report from the supplier's `runtime_output` under `symfony/`. The managed
receipt and log stay under `symfony/var/build/`; copy required evidence into the canonical TASK run before
disposable output is retired. Standalone evidence stays under the checkout's ignored `.runs/build/`.

Reuse requires identical source, installed dependency contents and lockfile, governing instructions, exact Unit
artifact and original evidence. It does not fingerprint database contents, container identity or inherited
environment. Known planning records and generated Markdown views are excluded from application inputs; planning conventions,
agent instructions, ADRs, templates and executable planning inputs remain covered. Symlink targets and bytes/modes are covered. Missing, changed or unreadable
evidence cannot qualify a hit. Concurrent builds refuse the same checkout's lock.

A cache hit skips fresh application checks. A miss runs the entire gate against the prepared environment and
reports its reason and exit. The local gate never installs dependencies, builds images or starts services. `--force` invalidates the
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

Use this section only for standalone delivery and recovery on the owning installation.
Use [managed TASK retirement](#managed-task-retirement) for a checkout bound to `fight-project`.
Standalone ordinary `down` is not data disposal. After verifying which worktree owns the state and that it may be lost,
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
Finish holds source for an alternate locator or a Docker resource plausibly tied to the checkout. For images,
that includes selected or alternate project tags/labels, a checkout path in ownership metadata, or an actual
same-image consumer tied to the checkout (including stopped containers). This includes build-only selected
projects without containers. These signals can hold source but cannot authorize deletion. An unused image in an
unrelated namespace does not hold finish just because it has no checkout label. Foreign images are left intact;
complete mount and storage checks still apply. Canonical main must support this runtime identity before that guard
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

Finish saves the original Git, Docker and tooling identities in private `.runs/handoffs/runtime-retirement/`
evidence in the canonical checkout before the first shutdown effect. If that write fails, finish does not stop
Docker. Once recorded, selected Docker teardown does not need a write into generated settings. If settings
are unwritable or source is held, retain settings, source and Git registration and fix only the reported hold.

Before source or config removal, finish checks configured paths from the complete Docker inventory before
and after the shared Agent OS host-reader scan. The scan reports the operation and whether `source` or
`generated-config` is held. Clear an active reader or restore target visibility, then repeat the same operation.
Nested Git work, aliases, foreign owners, unknown storage, overlapping paths and unresolved running binds can
also hold removal. An unqualified parent mount also holds removal; the provider does not
currently qualify a legacy masked-parent mount. The tool never asks a peer to attest to its own mounts.
Finish inspects effective pre/post-remove hooks in both canonical and target contexts. Only absent hooks or
the exact repository Docker-down hook qualify. Unknown or changed hooks hold source after Docker teardown.

On macOS and Linux, finish checks the source tree's metadata and checks it again after the final configured-path
and reader checks, before native recursive removal. In a disposable feature delivery or QA checkout, only the
exact `client/node_modules/` and `vendor/` directories qualify as dependency output for hard-link checks, and
only if neither the admitted commit nor the Git index tracks a path at or under that root. Symfony checks file
type, ownership and filesystem. Agent OS must account for every name of a hard-linked regular file within the
same install root; it does not combine roots or follow symlinks. Unaccounted links, hard links outside these
roots, and special files still hold source. Managed Codex finish keeps the single-link rule throughout. Before
teardown and before recording a removable start, managed Codex finish checks the linked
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
retrying. Do not recreate the worktree or retry through a branch name. Keep the original locator and surviving
recovery record; do not reconstruct either. Docker retries admit only the original surviving resources. Once
source removal is admitted, retry requires Docker to still be retired; it will not stop a newly started runtime. Only an admitted
managed Codex retry can have missing tracked entries or a missing `.git` pointer. The original index must still
match publication, and surviving entries must match the published paths, Git modes, and raw file bytes or symlink
targets. If they differ (including bytes changed by a checkout filter), or Git or the source cannot be verified,
finish holds for inspection. If only the exact
empty, owned config directory remains, finish can remove it without inferring or touching a Git ref. A repeat
after complete retirement is harmless. Main, QA refs, fixtures and ordinary down do not use this delivery exception.

## Exact-revision application verification checkouts

These are standalone fixture instructions. For managed QA use the installed runbook and the bound disposable
checkout procedure in [managed TASK retirement](#managed-task-retirement).

Use a separate, explicitly authorized disposable checkout for unpublished application verification. Before
allocating it, verify the requested commit, that the new path and ref are unused, and that no old runtime or
locator exists for the path. Inspect effective Git checkout hooks (including `core.hooksPath`), target wrappers,
Compose inputs and Worktrunk removal hooks. Use only trusted revisions and hooks; never bypass them. Keep proof,
logs and anything worth keeping outside the fixture. Never use main data, keys or shared stores.

From canonical main, substitute the approved lowercase `task-NNNNN` and full commit OID:

```sh
root=$(git rev-parse --show-toplevel)
ref="qa/$task/$oid"
fixture="$(dirname "$root")/.worktrees/$(basename "$root")/source/qa-$task-$oid"
test "$(git rev-parse --verify "$oid^{commit}")" = "$oid" &&
  git worktree add -b "$ref" "$fixture" "$oid"
git -C "$fixture" status --short --branch
git -C "$fixture" rev-parse HEAD
```

Stop on a partial or mismatched allocation. Reuse an existing exact `qa-$task-$oid` registration under
`$root/.runs/worktrees/` without moving it. Neither arbitrary external paths nor the managed Codex layout qualify.
Use the exact path, with fixture-local synthetic settings and
no Compose project override. Do not set an upstream or publish the QA ref. For an enrolled test, qualify the
supplier's explicit enrollment and the exact project's DNS, TLS and route prerequisites **before** starting.
With those prerequisites and its local account settings ready, run the fixture's own
`./bin/up --worktree "$fixture" --task TASK-NNNNN` (substitute the actual TASK). Do this before gate-only
preparation; never switch its Compose identity or use a custom overlay.

After collecting evidence, leave the fixture and stop its consumers. For an enrolled fixture, use the exact
fixture's `bin/down --worktree "$fixture"` and verify its route is down. While it is still registered, follow
Fight's `docs/engineering/LOCAL_DOMAINS.md#retire-a-worktree-binding`: review and apply an exact `bin/local-domain
plan --remove --project-root "$root" --worktree "$fixture"` plan from the supplier, then verify absence with
`bin/local-domain status`. Retire only that fixture's owned routing/certificate material through the supplier's
scoped procedures; leave the shared leaf and peer routes in place. Keep the same supplier configured for closeout.

From canonical main **if it has `finish-qa`**, or a separately verified, surviving registered
`feature/task-NNNNN-*` checkout for the same TASK that contains the command, run:

```sh
./bin/runtime finish-qa --worktree "$fixture" --oid "$oid"
```

Before publication, the authorized exact candidate checkout can be that surviving runner. Check its revision,
clean source and effective hooks, and do not run from inside the fixture or switch the primary to obtain the
command. If neither safe runner is available, do not allocate the fixture. The tested revision need not contain
`finish-qa`, but its runtime and hooks must qualify under the surviving runner.

This command consents to discard the exact fixture's owned containers, networks, image tags and named volumes,
not the builder cache, shared services or the primary. It applies the same owned Docker teardown and native
source guards as delivery finish, without requiring publication. Only the exact audited Docker-down hook or absent
removal hooks qualify. A missing runtime locator is acceptable only if the scoped runtime and state are absent;
never recreate a locator or point at an alternate project to override a hold. The command verifies binding absence
read-only; it does not retire a binding, unload DNS, or change trust.

Keep the fixture clean. The command treats only `.env`, `.env.local`, generated `config/reference.php`, the
`vendor/`, `client/node_modules/`, `public/dist/`, `.phpunit.cache/`, `var/cache/`, `var/log/` and
`var/reports/coverage/` output trees, and the individually named startup keys, TLS files, verified origin and
startup-generated files under `var/account/` and `var/local-runtime/` as disposable. Never put private data or
verification evidence there. Other untracked or ignored files, changed tracked bytes, unknown ownership,
active consumers and protected paths hold source. Do not write to or restart the fixture during closeout.

Docker retirement can complete before a later source hold. A native removal refusal can leave some files gone;
inspect before retrying only the same absolute path and OID. Do not reconstruct source or the locator to force
progress. The exact locator remains until final Git/config closeout. Without a locator, only an empty owned
state directory can be removed, and only after source, registration and runtime are absent. Successful closeout and a
repeat leave the exact QA ref at the requested OID, with no source, registration, runtime or generated config.
Check these separately; never use delivery `finish` or runtime-free removal as a substitute.

## Runtime-free qualification fixtures

An owning qualification caller can pass `runtime_free_fixture=True` to
`scripts/local_tooling/worktrunk.py`'s guarded `remove` with the fixture's canonical primary, exact linked
checkout and expected commit. This is for generated local Git fixtures. The caller must establish ownership.
The guard requires absent remotes, application declarations, runtime settings and project Docker resources,
successful native inventories and absent effective removal hooks. The existing source, ancestry, consumer
and protection checks still apply. Retry only with the original absolute path. Published delivery and
application or QA environments use the Docker-first path above.

## Local QA and shared HTTPS

For a browser check, use the exact HTTPS origin printed by startup and keep certificate checks enabled.
For an enrolled checkout, follow the supplier's `docs/engineering/LOCAL_INGRESS.md` for scoped DNS, leaf and
front-door prerequisites before starting. A loaded gateway route alone does not verify the Symfony account origin. Stop the
selected worktree with `./bin/down --worktree "$PWD"`; follow the supplier's retirement procedure for its binding
and any certificates or front-door changes. Do not remove another checkout's routes or a shared leaf.

For current enrolled linked QA, this procedure supersedes the supplier-owner confirmation instruction in
[TASK-00027](../../planning/tasks/00027-TASK.md#reuse-supplier-evidence-for-enrolled-linked-qa). Before running a
check that needs an enrolled fixture, QA inspects and records the installed Fight supplier revision, exact linked
binding and ingress mode, and behavior the check depends on. QA compares those details with the authoritative
supplier evidence and reuses it only if all match. A historical PR alone does not prove what is installed or
what happened to this binding. If proof is missing or mismatched, the supplier owner supplies the missing
source, access or capability; QA makes the comparison and judges the result. Binding creation and retirement
remain with the authorized Fight owner. Verify absence of the exact binding before removing fixture source.

[QA](QA.md#execution-and-evidence) operates the browser or HTTP client and keeps sanitized observations. For an
explicitly authorized enrolled fixture, prove withdrawal over the same registered origin with normal DNS and
certificate verification before and after stock teardown. Check the protected peer origins remain usable.
Record binding and route evidence separately from the Docker, Git and source outcomes. Binding absence or an
unenrolled loopback failure cannot prove withdrawal. If required proof, the exact binding, trusted route or
an authorized fixture is unavailable, report the affected check as incomplete, naming the unverified behavior,
impact, exact gap, prerequisite owner and next QA action. Continue unaffected checks. Do not ask the owner to
run or confirm a test. Never alter shared ingress or substitute another checkout to obtain evidence.

## Maintainer ownership

`etc/local-tooling.json` binds local runtime setup, the gate and artifact paths. Update it whenever
those contracts change. `scripts/Runtime` owns PHP selection, Compose operations and guarded removal. The native removal policy came
from Fight Agent OS `scripts/resource_lifecycle` at `cbdf91562b2a5a8afb1c67cb83f24891f52015c5` (2026-11-02).
The stock host commands use the installed Agent OS API. Symfony still owns its planning records, archive
eligibility, application gate and cache rules. The optional `scripts/local_tooling/worktrunk.py` compatibility
entry is only for existing fixture callers; the stock commands do not use it. Changes require explicit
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

An enrolled primary uses `./bin/up`. Select an enrolled TASK worktree with
`./bin/up --worktree /exact/path --task TASK-NNNNN`. Startup reads existing bindings with `local-domain status`,
checks the exact native checkout and TASK, and uses the registered hostname and Checkout UUID unchanged.
Route a missing binding to the enrollment owner for that prerequisite, not for startup or test evidence.
Account readiness checks use the selected `APP_ENV` but do not require a particular environment name. Enrolled startup pins web debug off, even if it is enabled in `.env`
or the shell. The web entrypoint uses the ordinary application composition for routed `dev` and `test` settings,
without loading private diagnostics or test fixtures. Use an unenrolled loopback checkout for private `dev`
diagnostics. `--build-only` does not start a gateway (an explicit `--task` still
checks the binding). Gate-only preparation never calls Fight ingress.

For a fresh enrolled worktree, run the enrolled `up` before gate-only or other old-project preparation.
If an earlier project or its state already exists, stop and ask its runtime owner to reconcile it separately.
Do not rename or adopt it, clear the locator to force a second runtime, or discard volumes to make startup pass.
Primary and unenrolled Compose identities do not change. The linked Compose identity is not the DNS hostname.

The Symfony `https` gateway uses the existing Fight project base/wildcard leaf on `fight-local-ingress`, then
proxies to the selected checkout's `server` on its own `app-network:8080`. Neither service publishes a host
port in enrolled mode. Symfony skips generic preview; use the native gateway rather than tweaking preview
ports or supplying a custom Compose file. Startup confirms the new route by reaching this exact backend over
verified HTTPS before checking the account API and assets. Missing or changed bindings, unavailable supplier,
invalid TLS or a bad route prevent readiness; there is no `.localhost` fallback. An interrupted start can leave
partial services. Inspect the selected runtime with `./bin/runtime docker ps`, and use the exact checkout's
normal `down` if it must be stopped. Startup does not change trust, DNS or the shared supplier, or move existing volumes.

`bin/ingress` can use the same discovery pointer when `--supplier` is omitted.
The supplier's local-domain preview/remove operation retires bindings explicitly
before source retirement; `bin/down` stops runtime but retains names for restart.
Project leaves cover the base and one-level wildcard; use explicit certificate
`renew`/`restore` and refresh affected gateways, preserving the shared CA.

This adapter rollout was authorized with Fight Agent OS TASK-00589 on 2026-11-10.
Only local tooling changes; no framework product capability or dependency upgrade.
Validate with native commands and this repository's full gate. Independent acceptance,
publication and live installation remain separate from implementation.
