# Local Docker, worktrees and build evidence

Use these commands when preparing, validating or retiring this repository. Runtime wrappers require Git, Docker
Compose with `up --wait` support, and normal dependency access. Local HTTPS also uses OpenSSL and curl. `bin/runtime`
selects a pinned PHP 8.5.8 CLI for macOS or Linux (arm64 or x86_64), verifies the download against its platform SHA-256,
and caches it in this repository's Git common directory. Run `sh scripts/runtime-php --version` to prepare or inspect
it before Docker starts. Without that cache, restore download access rather than using system PHP. Python 3.9+ is
still needed for build, planning and `bin/ingress`, not the PHP runtime wrappers. Worktrunk is needed only for
guarded source removal and must support `remove --foreground --format=json --yes`.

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

Git registrations resolve paths, branches and unambiguous short names. The default project hashes the canonical
checkout path, so a branch change does not rename resources. Set `HTTPS_PORT` explicitly for simultaneous
checkouts. Inspect the actual loopback port with `./bin/runtime docker compose ps`. Start with
[local account setup](LOCAL_ACCOUNT.md) for pinned dependencies, migration, private services and explicit trust.
Startup never imports data, DNS or trust from main. If it reports an existing database under the former project
name, stop and reconcile that project's volume and credentials. Reusing its exact name is an explicit override,
not a volume move; preserve the old origin binding for inspection before switching origins.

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

Ignored `var/worktrees/<project>/` in canonical main contains generated Compose configuration and a locator,
not a second resource inventory or a worker/PID admission ledger. Application boot never depends on `.runs/`.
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

The outcome must survive outside disposable source. Finish invokes down first and checks the exact live PR,
ref and published OID. Save anything needed from the checkout in the PR or surviving outcome before running
finish: the delivered checkout's ignored files are disposable.

For a registered delivered `feature/*` worktree, finish retires the Git-ignored `client/node_modules/` and
`vendor/` installs before the ordinary guarded Worktrunk removal. Missing roots are harmless. Finish qualifies
clean source, effective hooks, active consumers and dependency metadata without reading dependency file contents.
It holds on tracked or nested Git entries, path aliases, foreign owners or filesystems, unsupported entries and
native protections. It rechecks qualification before each root, then uses one native recursive removal per root
that does not cross filesystems or follow symlinks to their targets. These checks are snapshots, not locks. A hold
stops further removal and names any roots already retired or possibly partially removed. Inspect the actual
state before retrying with the same original absolute path. This step does not apply to main, QA or fixtures.

Before removing the remaining source, finish still checks cleanliness, consumers and filesystem protections.
It checks effective pre/post-remove hooks in both canonical and target contexts. Only absent hooks or the exact repository hook
in `.config/wt.toml` are admitted; unknown/user/changed hooks retain source without suppressing Docker down.
Native per-invocation consent never persists trust or skips a hook. A canonical checkout missing the supported
`bin/down` must adopt it through normal delivery before removal; do not patch an active main checkout to
circumvent that hold.

An open PR qualifies once it is ready for review and its exact head is published. Check status
does not affect cleanup. A verified merged PR also qualifies.
Finish removes the checkout with Worktrunk's ordinary clean-source check and uses its
`--force-delete` branch option for the exact published local branch. The remote PR branch survives.
Verify source, registration, local ref, runtime and generated config absence separately.
After successful retirement, repeat using the original absolute path; do not redirect through a surviving ref.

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
