# Shared skill project context

The invocation checkout is the target; the installed skill resource is its provider. Matching TASK IDs or a skill's
filesystem location never select a different repository. Resolve provider links from the supplied skill location,
not a guessed machine path. Do not copy the skill suite, create compatibility symlinks or install global resources.

## Routing-only context

For `next`, “What's next?” or an unqualified `/ask-matt`, read the routing entry in root AGENTS.md, then use
[lightweight routing](../../planning/CONVENTIONS.md#lightweight-work-routing). The sole Board remains
[planning/tickets/BOARD.md](../../planning/tickets/BOARD.md), not the provider's `planning/tasks/BOARD.md`.
Use local section names, status vocabulary, Wayfinder inventory and current handoffs. Apply the local Build
recommendation rule to **Now** and **Waiting** when the executable queue is empty. Build records the operator's
selection during setup. Do not load full execution context merely to recommend.

## Execution and substantive planning context

Read [README](../../README.md), [Architecture](../../ARCHITECTURE.md), [Foundation](../../planning/FOUNDATION.md),
[planning authority](../../planning/README.md), [conventions](../../planning/CONVENTIONS.md), the selected record
and accepted parents. Resolve Git root/common-directory/worktrees, branch/base and ownership before mutation.
Preserve an already selected checkout and authorized branch.

| Provider reference | Target authority |
| --- | --- |
| Architecture and application ownership ADR | `ARCHITECTURE.md`, accepted local requirements and installed public package contracts |
| Foundation | `planning/FOUNDATION.md` |
| Engineering, execution, review, QA, landing, handoffs, scratch, build | Corresponding documents in `docs/engineering/` |
| Detailed quality checklist | Provider checklist, applied only against local standards and accepted scope |
| Board | `planning/tickets/BOARD.md` |
| Planning templates, metadata, IDs, archive operations | Local `planning/CONVENTIONS.md` and directory templates |
| Runtime, preparation, gate, focused checks | Local `./bin/*` commands and `docs/engineering/BUILD.md`; Compose PHP service is `api`, not `web` |
| PR body template | `.github/pull_request_template.md` |
| Product-specific APIs, frontend, PostgreSQL, managed Runner or release machinery | Non-applicable unless a local requirement explicitly introduces that boundary |

Apply substitutions to nested references too. Preserve legacy `T-` requirement parents and PRDs; never rename
records to satisfy a provider example. New records still use the local allocation/approval rules. Provider
planning, historical receipts and managed infrastructure are not prerequisites or facts about this target.
An absent optional profile is not a blocker; a missing required capability or conflicting requirement is.

## Delegated delivery

`./bin/build` runs local checks. Explicit `build TASK-NNNNN` delegates Work, Review, QA and Land within
the operator's permissions, including authorized non-force publication. It does not grant merge, release
or deployment. Give each role the TASK, checkout, branch, base, exact candidate, local instructions,
permissions and evidence paths.

Check the registered checkout, exact revision, active writers and matching evidence before resuming.
Use fresh agents or direct handoffs for independent Standards and Spec reviews, then independent QA.
A failed launch supplies no verdict. Start the missing assessment directly without a dispatcher or session receipt.
