# Local Docker, worktrees and build evidence

Use these commands when preparing, validating or retiring this repository. Runtime wrappers require Git, Docker
Compose with `up --wait` support, and normal dependency access. Local HTTPS also uses OpenSSL and curl.
Planning and archive are offline and do not use Docker. Agent OS invokes Worktrunk for eligible managed source retirement.

## Agent OS host tooling

Runtime, ingress, planning, archive and the host part of the build use Agent OS's private PHP, separate from
system PHP and the `api` service. To install the workstation launcher, follow the
[Agent OS managed setup](https://github.com/johnnickell/fight-agent-os/blob/8ef3cbda3ba4a5e2d529721d8dc9594ab10c9957/docs/engineering/LOCAL_TOOLING.md#install-and-select-an-exact-provider)
using `install-tooling --managed` and the supplier's verified kit for your platform. This guide shows the
procedure; select the release through Agent OS. Check the active pair and capabilities with:

```sh
"$HOME/.fight-php-tooling/fight-tooling" discover active 1 runtime,ingress,retirement,consumer-recheck,configured-mounts,planning,archive
```

This check neither starts Docker nor sets up an ingress route. For automatic build selection also check
`fight-tooling discover active 1 verification-selection` using that same launcher. If the installed pair lacks it,
`./bin/build` reports the missing capability and selects full checks. Use a verified capable Agent OS pair to
restore shared selection; other operations keep their own requirements. Update or roll back the workstation default through
Agent OS. A local invocation selects one pair before dispatch; do not substitute a different pair after a selection
failure. For a qualified separate store, set `FIGHT_TOOLING_STORE` to its absolute path. `FIGHT_TOOLING_PAIR` selects
an installed exact pair, for example when restoring a known installation without changing the workstation default.
For a historical standalone retirement, recover the exact pair recorded by its original caller. See
[historical recovery](#recover-historical-standalone-retirement). Managed retirement uses the selected
`fight-project` installation, not the standalone PHP tooling retirement API.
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
configuration. Composer runs without waiting for FPM or PostgreSQL. Migrations wait for Composer and healthy
PostgreSQL, then check the Console origin and database identity before changing the schema. FPM and the optional account worker wait
for migrations. Assets wait for Composer, and the edge waits for healthy FPM and built assets. The readiness
hook checks the HTTPS response and asset bytes at that exact loopback origin before recording it.
`status` and `logs` do not run either hook or enroll a route. [TASK-00042](https://github.com/johnnickell/project-symfony/blob/fe3f490b8bbd93d336946ed1bc56bd481838544d/planning/tasks/00042-TASK.md)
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
only the original command on the saved selection; do not run standalone `bin/down` or a second remover.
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
runtime configuration in the cache. This cache stays with its original owner for separate cleanup. Competing layouts, aliases and misplaced runtime files hold selection.
Removing the allocation declaration changes only future allocations; it does not move existing state.

Main containers that mount the checkout at `/app` hide `/app/.runs/worktrees` behind an empty, read-only
mount. The same mask applies to main's portable one-off PHP container. Isolated worktrees still see their own
source. To adopt this on a running main stack, its owner runs stock `./bin/up` from main with the existing
project identity and verifies that Compose recreated the relevant containers with the read-only mask. Do not
restart main as part of worktree cleanup. The mask controls what main can see; it does not change the configured
host bind. A configured parent bind still holds historical standalone source retirement even when the visibility check passes.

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

## Docker build cache and existing images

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

The selected runtime directory contains generated Compose configuration and a locator, not a second resource
inventory or a worker/PID admission ledger. Application boot never depends on `.runs/`.
Keep evidence while consumed; record final results in the existing work record/PR before retiring exact owned
scratch and generated output. Preserve unknown/unique data and unrelated sessions. No new TASK record is
required for this explicitly authorized rollout.

## Retire Docker before source

For new TASK delivery and QA, use [the selected fight-project retirement](#managed-task-retirement).
Do not use `wt remove` directly: it does not own the runtime or authorize deleting it. This revision
has no automatic Docker-down hook and does not remove standalone source.

Ordinary standalone `./bin/down` keeps named volumes, keys and images. To explicitly discard an
owned standalone worktree's Docker volumes and image tags, verify the exact Compose identity and
that its data is disposable, then run `./bin/down --worktree /absolute/registered/path --volumes`.
Use the same `COMPOSE_PROJECT_NAME` if the worktree was started with an override. This command does
not remove source or keys; stop on an ownership refusal. Never run it to clean up a managed TASK.

### Recover historical standalone retirement

Existing `finish`, `finish-qa` and runtime-free fixture operations stay on their original repository
revision and tooling pair. Preserve the original checkout, data, Git registration, locator, exact
arguments and any saved intent. Resume from a surviving checkout of the verified compatible caller
revision, not by converting the allocation, changing the recovery record, or bypassing its hooks.
If you cannot verify that caller and pair, leave the remaining resources intact. The
[pre-adoption runbook](https://github.com/johnnickell/project-symfony/blob/19b5a204d013d0d6bc0ccb29a6c1eea3d6f21b67/docs/engineering/LOCAL_TOOLING.md#retire-docker-before-source)
explains the original contracts, including how to resume partial operations and verify the outcome.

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

`etc/local-tooling.json` declares the fight-project application hooks and Compose inputs. Agent OS
owns managed lifecycle and source retirement. `scripts/Runtime` still serves standalone and hosted
preparation, shutdown and inspection, plus the Symfony-owned application hooks. Symfony owns its
planning, archive eligibility and application checks. Verify tooling directly with the owning commands,
not with new product tests.

Local development builds set native `BUILDX_NO_DEFAULT_ATTESTATIONS=1` for the build command so cached executable layers retain a stable immutable image identity instead of a timestamped attestation index. Release/publication commands retain their own policy. This does not permit publishing local images.

Use `./bin/runtime docker ps` to list all selected-checkout containers and their published ports, including plain-run tool previews. `docker compose ps` lists Compose services only.

Symfony's debug web and test kernels can both overwrite the ignored `config/reference.php` configuration aid.
It does not affect lane selection and is not a verified output.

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
