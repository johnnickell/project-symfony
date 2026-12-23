# Landing

Publish one independently accepted TASK and return merge control to the human. Read [project context](PROJECT_CONTEXT.md),
current requirements, Board, canonical [Review](REVIEW.md) and [QA](QA.md), branch/base/head, remote PR state and
resource ownership. Explicit Land or delegated Build authority permits bounded non-force publication and owned
cleanup, not implementation repair, force push, approval, merge, release, deployment or planning archive.

## Acceptance and reconciliation

Ordinary landing requires independent acceptance, applicable QA PASS or justified N/A, and required verification.
A newer QA FAIL or unresolved identity defeats an older PASS. Missing optional CI is disclosed, not invented as
an acceptance prerequisite. Preserve explicit local/TASK hosted requirements and actual hosting restrictions.

An advancing base can be reconciled mechanically: record old/new OIDs, inspect range-diff and interacting base
changes, regenerate authorized planning views, and run fresh required checks. Rebase only an unpublished branch;
never rewrite published history. Record the provenance bridge in ignored task evidence, not by rewriting the
independent report. Changed requirements, instructions, dependencies, behavior or uncertain integration need
fresh independent review; Land cannot repair implementation defects.

## Candidate and administrative closeout

Acceptance belongs to exact implementation candidate A. A later administrative B may contain only truthful
completion/PR metadata and generated views, not requirements or implementation changes. Under this convention,
verify the exact published PR head and ready state for B. Hosted checks govern merge.

Keep full acceptance, bridge and delivery evidence in canonical ignored reports and task runs; no new tracked
acceptance narratives. Follow the [TASK evidence conventions](../../planning/CONVENTIONS.md)
for tracked metadata. Once the subject PR exists, its body or a stable comment can serve as `review_evidence`
when it accurately identifies the canonical independent verdict, the reviewed commit, and any reconciliation
to the delivered head. Verify the published text against the canonical report before recording its URL.
Use the PR's verification results or the exact successful build run for `verification`. Terminal updates roll up eligible parents automatically. If required tracked evidence fields cannot be satisfied without prohibited
new narratives or unavailable references, keep status pending and request the specific owner decision. This is
not authorization to remove validators or migrate planning storage.

## Verify, publish and clean

Run focused checks, planning validation, diff check and the canonical [build](BUILD.md) on the final owned tree
before committing/publishing. Refresh views only for authorized metadata changes. Stage explicit owned paths.
Use the local [PR template](../../.github/pull_request_template.md) and verify title `TASK-NNNNN — <TASK title>`,
the bound target base, correct head branch and exact remote OID. Before reconciliation, pre-publication and
final handoff resolve the live GitHub default against Symfony's `develop` policy and existing subject PR using
the resolved provider's `bin/bind-land-target`. Pass the selected checkout as `--root` and Symfony's integration
branch as `--policy develop`. When the subject PR exists, also pass its exact URL as `--pr` and its branch as
`--head`. Retain the JSON observation and use the bound base throughout. Stale `origin/HEAD` is not
authority; default/policy/PR conflicts require explicit owner disposition, not silent retargeting. Reuse the existing TASK PR; never create duplicates after
an uncertain request. Mark the TASK `done`, refresh planning views and publish a non-draft PR. Mark an existing draft ready.
Report hosted CI as observed and proceed immediately to guarded resource and worktree cleanup.

Publish sanitized required captures only within publication authority using available, verified upload support.
Inspect partial results before retrying, and confirm audience access. Local paths are not published PR evidence.
An unavailable capture/upload path is a named delivery prerequisite, not fabricated success.

Land closes independently accepted TASKs, eligible parents and applicable current Board/Roadmap/README/docs
during delivery. Preserve historical acceptance/publication and canonical independent reports. Keep exact live
delivery/cleanup results in the durable ignored receipt and actual PR, not a tracked marker/table, persistent
pending-merge queue or recurring post-merge planning chore. Human merge remains separate; preserve open-PR
remote heads. Planning checks stay offline.

Publication, current authored/generated handoff synchronization and eligible local resource retirement are
separate required obligations. For a Build bound to `fight-project`, use [managed TASK retirement](LOCAL_TOOLING.md#managed-task-retirement)
after exact delivery verification and outcome recording. Verify selected runtime, source, Git registration,
local ref and settings separately. Resume the same command for a partial result. Do not run standalone finish
or add whole-engine inventory, peer mounts, host readers, alias, recursive dependency or unrelated-container
stability checks to managed published cleanup. QA follows its separate rules.

For standalone work and recovery on its owning installation, apply the resolved provider's `docs/engineering/LANDING.md` cleanup-only intake,
inventory/preservation, live-consumer, Git/Docker retirement and postcondition/resume sections (TASK-00534 plus
qualified TASK-00537) with Symfony's gates. Use Symfony's [Docker-first finish](LOCAL_TOOLING.md#retire-docker-before-source)
for exact proven delivery of an inactive, disposable registered feature worktree in either supported layout,
or an explicitly selected managed Codex delivery. There must be no unpublished commits; local edits and ordinary
untracked files are disposable only under the feature delivery contract. Other
cleanup retains its existing cleanliness and preservation requirements. Verify filesystem, registration, local ref,
runtime and generated config separately, and confirm retained data and evidence.

Verified merged cleanup-only needs no metadata correction PR or repeated acceptance gate. Discover orphan stacks
independently of registered worktrees, corroborating paths/source/topology/data ownership rather than names.
After the worker exits continue from the safe checkout with original model/ledger/authority, preserving active
coordinators. Positively qualify Docker VM read-only sharing using all containers (including stopped), parent
mounts, host cwd/writers and stable preservation manifests. Unknown readers hold; never shut down the shared VM.
Preserve active/shared resources, dirty source outside the verified delivery exception, independent reports,
credentials and durable data. Capture exact
creating-container mounts and named/image-anonymous volume creation provenance before creator removal.
Inventory created versus merely used/shared containers, networks, volumes, images and caches with size, discard
authority, dependencies and disposition. Reobserve exact identity and all consumers, including stopped ones,
before each normal exact effect. Unknown/shared/durable/excluded or denied inspection holds without force/prune,
shared shutdown or suppressed cleanup errors. Resume only missing authorized effects and verify actual absence/
preservation; a held resource means incomplete cleanup with an exact finite recovery action, not successful Land.
Never archive planning records as a completion side effect. End with actual delivery state and distinct cleanup
results; human merge is separate.
