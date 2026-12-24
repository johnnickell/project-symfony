# Fight Symfony Starter

## Work routing

For “What's next?”, `next`, or an unqualified `/ask-matt`, go straight to the
[Board](planning/tickets/BOARD.md), before general orientation. Follow
[lightweight routing](planning/CONVENTIONS.md#lightweight-work-routing): run the read-only planning validator once,
read the current human decision and all active TASKs, otherwise the first executable ready TASK in Board order.
When both queues are empty, apply the linked routing rule to Waiting.
Use the [Wayfinder inventory](planning/wayfinder/README.md) and current planning handoffs; do not infer completed
decomposition from closed maps or child counts. Recommend and stop. Historical publication checkpoints do not
create current merge actions or recurring post-merge planning work. Full execution guidance loads only when invoked.
The Board retains its stable path; shared skills use the [routing substitution](docs/engineering/PROJECT_CONTEXT.md#routing-only-context).

## Project guidance

Keep verification proportional to the changed behavior. Each added check must cover a concrete risk that
existing checks do not already cover. Do not duplicate dependency installation, validation, test suites or
release lanes for unchanged inputs unless needed to verify a specific risk. The full gate runs application
checks fresh; reuse qualifying evidence for unchanged behavior and prepare dependencies only when needed. Validate tooling with its owning commands, without adding tests of wrappers, checks or release
machinery. Investigate flaky failures; do not hide them with retries or accept a warm rerun as proof that a
clean build works. Expand release certification only for an explicitly approved compatibility requirement.

For execution or substantive planning, read [README](README.md), [Architecture](ARCHITECTURE.md),
[Foundation](planning/FOUNDATION.md), [planning authority](planning/README.md), [conventions](planning/CONVENTIONS.md),
and the selected record/parents. Apply [shared skill project context](docs/engineering/PROJECT_CONTEXT.md) to provider
references; the invocation checkout remains the target. Keep installed skills with their provider, without copies,
symlinks, global setup or runtime enrollment. Use the installed writing-for-agents skill for instruction changes.

For Docker preparation/teardown, isolated worktrees and guarded source removal, follow
[local tooling](docs/engineering/LOCAL_TOOLING.md). Use [canonical build selection](docs/engineering/BUILD.md#choose-the-verification-lane)
to prepare only the applicable checks. Verify the linked guide's Agent OS tooling capabilities before using host wrappers;
never substitute system PHP or a sibling checkout for managed host tooling.

For ingress changes, follow [TASK-00042](https://github.com/johnnickell/project-symfony/blob/fe3f490b8bbd93d336946ed1bc56bd481838544d/planning/tasks/00042-TASK.md). Fight owns the registry and binding
selection; Symfony owns checkout identity, runtime, gateway and teardown safeguards. Do not add registry
parsers or version checks, enroll as a side effect of startup, or switch origins when a required supplier or
binding cannot be verified. Keep intentional unenrollment and independently safe shutdown working. Qualify
adoption on disposable v3 infrastructure, not the live registry or shared services.

- [Engineering standards](docs/engineering/STANDARDS.md): ownership, interfaces, PHP, HTTP and meaningful tests.
  For PHP entry-point work and review, follow the [repeatable Symfony PHP checks](docs/engineering/PHP_STANDARDS_CHECKS.md).
- [Execution](docs/engineering/EXECUTION.md): implementation, repair, verification and committed handoff.
- [Review](docs/engineering/REVIEW.md), [QA](docs/engineering/QA.md), [Landing](docs/engineering/LANDING.md): independent
  acceptance, behavioral evidence and authorized publication. QA runs its own checks and collects its own evidence;
  voluntary previews and human decisions, including merge, do not supply test proof.
- [Handoffs](docs/engineering/HANDOFFS.md), [Scratch](docs/engineering/SCRATCH.md), [Build](docs/engineering/BUILD.md):
  next actions, canonical ignored evidence and actual verification mechanics.

Land owns [publication closeout](planning/CONVENTIONS.md#publication-closeout): accepted TASK/current-doc closure,
exact live own-PR/default/head/remote validation and eligible owned local Git/Docker/storage retirement. Human
merge and open-PR remote-head preservation remain separate. No tracked pending-merge queue or recurring
post-merge bookkeeping. Planning checks stay offline; preserve historical acceptance/publication and reports.

## Non-negotiable boundaries

Consume Fight Common and Fight AccessControl only as Composer packages. Never copy Domain/Application source,
reach into package internals or add a Fight bundle. Symfony owns namespace loading, autoconfiguration, aliases,
compiler passes, environment/HTTP/security composition and persistence/presentation adapters. Keep `src/*` and
inward dependencies; introduce new boundaries only for demonstrated use cases.

Use `handle()` for Actions and `respond()` for Responders. Preserve HTML and the explicit web JSON middleware /
bare-Kernel console split. Do not implement login, persistence, browser journeys, releases, publishing or visibility
transitions without local requirement and explicit TASK authority; legacy work retains its documented exception.

Preserve exact Unit-only owned-production statement coverage and meaningful integration/HTTP journeys. Never
weaken required hosted proof or public API compatibility to match another application. Do not create or restore
framework-support certification, receipt machinery or dependency certification matrices. Validate tooling directly
with owning commands, outside product suites; do not seed invalid fixtures to test the tools.

## Checkout, scratch and evidence

Choose the current checkout or an isolated worktree explicitly before implementation. Create feature branches
from `develop`, preferably `feature/task-NNNNN-<slug>`; preserve an existing authorized branch. Never commit directly
to `develop` or `main`, stage unrelated work, force-push, or infer publication authority from a commit.

Use categorized `.runs/` top-level directories from [Scratch](docs/engineering/SCRATCH.md), not loose dated folders.
Resolve canonical main through Git metadata. Follow [worktree layout support](docs/engineering/LOCAL_TOOLING.md#worktree-layout-support)
for new allocations and reuse exact registered checkouts, including legacy ones. Keep application state under
`var/` and caches under `var/cache/<tool>`; keep Compose control files outside main for new sibling worktrees.
Preserve active/shared resources; archive legacy scratch only through an inspected reversible manifest under explicit authority.
Never stage scratch. Canonical Review/QA reports and detailed execution evidence remain ignored; do not append new
tracked acceptance narratives or create planning records merely to store receipts. Existing planning requirements
and validators remain authoritative until a separately approved and verified storage cutover.

## Pre-submit gate

Use repository-owned `./bin/build`, `./bin/phpunit`, `./bin/composer`, `./bin/console`, `./bin/planning-check`,
and `./bin/exec`. For full verification, follow [Build preparation](docs/engineering/BUILD.md#preparation-and-isolation)
for the selected checkout; do not use standalone lifecycle wrappers for a bound TASK.
`./bin/build` is the single noninteractive local/hosted gate; the shared `/skill:build` coordinates delivery.
A proved planning-only comparison needs no application setup. Mixed or unverified inputs select the full lane.
Report the actual lane and distinguish skipped or reused checks from checks that ran.

For a long noninteractive build, use fresh task/run-specific names and paths:

```sh
screen -dmS <task>-build /bin/zsh -lc './bin/build > /private/tmp/<task>-build.log 2>&1; print -r -- $? > /private/tmp/<task>-build.exit'
```

Inspect the owned log and require an exit file containing `0`. Never reuse an old exit as proof or treat a
foreground timeout as a build result. Run the canonical gate before committing or creating a PR.

Before final commit/publication:

1. Record actual implementation/checks in ignored task evidence, with counts, coverage, warnings and limitations.
2. Keep `ready-for-human` while independent Spec/Standards acceptance is pending; a contributor cannot self-accept.
3. Apply automatic parent completion with any authorized terminal TASK update; no separate parent review gate.
4. Synchronize affected authored Board/Wayfinder/Roadmap navigation without adding acceptance narratives.
5. Preserve dependency history. Run `./bin/planning-check --write`, then `./bin/planning-check` for authorized metadata edits.
6. Run `git diff --check` and `./bin/build`; inspect and stage only owned changes.
7. Keep acceptance, QA, hosted proof, publication, human merge, release and deployment distinct.

Never archive tracked planning as a completion side effect. Run `./bin/archive-planning` only on explicit request,
review its dry run, then apply the exact selection. Scratch relocation is not planning archive authority.

## Clear communication

Lead human-facing replies, plans, reports, handoffs, PR descriptions and documentation with the result or
needed action. Use familiar words, short sentences and enough context to explain why. Explain necessary
technical terms; remove repetition and detail that does not help the reader. Preserve facts, uncertainty,
decisions, requirement strength, domain names, code and quoted evidence. Make factual corrections explicit.
Check clarity before sending; no separate rewriting pipeline or rigid word limit is required. Agent-facing
instructions still need precise conditions and boundaries.

Follow the local [testing guidance](docs/engineering/STANDARDS.md#test-quality-and-suite-balance) for coverage, useful tests and suite balance.
