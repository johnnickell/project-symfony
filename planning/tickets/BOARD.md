# Work Board

## Routing index

Read only current human decisions and active work below; otherwise the first ready TASK.
Use [lightweight routing](../CONVENTIONS.md#lightweight-work-routing) for validation and evidence limits.
[Wayfinder status and frontiers](../wayfinder/README.md) answer the decision-routing question.
Use the [Roadmap](../ROADMAP.md) and current handoffs for planning phases; do not infer full decomposition from closed maps.
Read the referenced current section, not the full historical record. Missing handoff/phase needs owner input.

This stable path is the sole human-decision and TASK execution Board. Source records own metadata; marked sections
are generated. Requirements never become executable merely because they are approved.

<!-- planning:mode -->
Active lifecycle: approved, authorized TASKs form the execution frontier.
<!-- /planning:mode -->

## "What's Next?" Contract

Return the human decision under **Now** and the current **Active Work** TASK; if none is active, return the first
eligible TASK under **Ready Frontier**. If neither section has work, follow the
[Build recommendation rule](../CONVENTIONS.md#lightweight-work-routing) using **Now** and ordered **Waiting** rows.
Do not start a second TASK because its ID sorts earlier.

## Now

[TASK-00043](../tasks/00043-TASK.md) delivers the Symfony Console reference implementation on the fresh PostgreSQL store from [TASK-00044](../tasks/00044-TASK.md).
See the [release plan](../ROADMAP.md#current-release-priority) and [earlier decisions](https://github.com/johnnickell/project-symfony/blob/fe3f490b8bbd93d336946ed1bc56bd481838544d/planning/tickets/BOARD.md).

## Wayfinder Review

No unblocked Wayfinder interview remains. WF-001 through WF-010 are closed, and
[EPIC-00005 — Complete AccessControl for the Symfony project template](../epics/00005-EPIC.md) has approved requirement
and TASK plans. This adds no implementation authority and does not change [TASK-00009](../tasks/00009-TASK.md)'s
approved scope.

## Active Work

<!-- planning:active -->
| Order | Record | Parent | Status | Blockers / gates | PR |
| --- | --- | --- | --- | --- | --- |
| — | None | — | — | — | — |
<!-- /planning:active -->

## Ready Frontier

<!-- planning:ready -->
| Order | Record | Parent | Status | Blockers / gates | PR |
| --- | --- | --- | --- | --- | --- |
| — | None | — | — | — | — |
<!-- /planning:ready -->

## Waiting

<!-- planning:waiting -->
| Order | Record | Parent | Status | Blockers / gates | PR |
| --- | --- | --- | --- | --- | --- |
| 1 | [TASK-00052 — Restrict Symfony bootstrap to the first User and align recovery](../tasks/00052-TASK.md) | — | ready-for-agent | —; execution authorization missing | — |
<!-- /planning:waiting -->

## Human Action

<!-- planning:human -->
| Order | Record | Parent | Status | Blockers / gates | PR |
| --- | --- | --- | --- | --- | --- |
| — | None | — | — | — | — |
<!-- /planning:human -->

## Needs Info

<!-- planning:info -->
| Order | Record | Parent | Status | Blockers / gates | PR |
| --- | --- | --- | --- | --- | --- |
| — | None | — | — | — | — |
<!-- /planning:info -->

## Needs Triage

<!-- planning:triage -->
| Order | Record | Parent | Status | Blockers / gates | PR |
| --- | --- | --- | --- | --- | --- |
| — | None | — | — | — | — |
<!-- /planning:triage -->

## Recently Closed TASKs

<!-- planning:closed -->
| Order | Record | Parent | Status | Blockers / gates | PR |
| --- | --- | --- | --- | --- | --- |
| 1 | [TASK-00001 — Activate the Three-Level Planning Lifecycle](../tasks/00001-TASK.md) | [T-00008 — Adopt the Three-Level Planning Lifecycle](00008-TICKET.md) | done | — | https://github.com/johnnickell/project-symfony/pull/15 |
| 1 | [TASK-00026 — Port Agent OS's guarded dependency removal to Symfony](../tasks/00026-TASK.md) | — | done | — | https://github.com/johnnickell/project-symfony/pull/61 |
| 1 | [TASK-00027 — Use Fight's enrolled hostname for Symfony startup](../tasks/00027-TASK.md) | — | done | — | https://github.com/johnnickell/project-symfony/pull/76 |
| 1 | [TASK-00028 — Qualify the Symfony PHP standards on a real entry point](../tasks/00028-TASK.md) | — | done | — | https://github.com/johnnickell/project-symfony/pull/65 |
| 1 | [TASK-00029 — Refactor Symfony HTTP, console, mail and persistence adapters](../tasks/00029-TASK.md) | [TICKET-00021 — Align the Symfony starter adapters with Fight conventions](00021-TICKET.md) | done | — | https://github.com/johnnickell/project-symfony/pull/66 |
| 1 | [TASK-00038 — Verify Symfony teardown and distinguish missing binds from unreadable paths](../tasks/00038-TASK.md) | — | wontfix | — | — |
| 1 | [TASK-00040 — Adopt shared PHP tools and verified Docker retirement in Symfony](../tasks/00040-TASK.md) | — | done | — | https://github.com/johnnickell/project-symfony/pull/95 |
| 1 | [TASK-00041 — Refresh Symfony Docker CLI and FPM to PHP 8.5.14](../tasks/00041-TASK.md) | — | done | — | https://github.com/johnnickell/project-symfony/pull/89 |
| 2 | [TASK-00002 — Codify Symfony Engineering and Independent Review Guidance](../tasks/00002-TASK.md) | [T-00009 — Establish Engineering and Independent Review Standards](00009-TICKET.md) | done | — | https://github.com/johnnickell/project-symfony/pull/19 |
| 2 | [TASK-00032 — Allow guarded Symfony finish outside the shared API mount](../tasks/00032-TASK.md) | — | done | — | https://github.com/johnnickell/project-symfony/pull/83 |
| 3 | [TASK-00049 — Adopt fight-project for new Symfony work and preserve existing runtimes](../tasks/00049-TASK.md) | — | done | [TASK-00040 — Adopt shared PHP tools and verified Docker retirement in Symfony](../tasks/00040-TASK.md) | https://github.com/johnnickell/project-symfony/pull/111 |
| 4 | [TASK-00004 — Upgrade HttpFoundation and Enforce the Patched Baseline](../tasks/00004-TASK.md) | [TICKET-00013 — Require a Patched Compatible HttpFoundation Baseline](00013-TICKET.md) | done | — | https://github.com/johnnickell/project-symfony/pull/21 |
| 5 | [TASK-00005 — Prepare the Compose PHP Service for Reusable Verification](../tasks/00005-TASK.md) | [T-00010 — Establish Reusable Local and Hosted Verification](00010-TICKET.md) | done | — | https://github.com/johnnickell/project-symfony/pull/22 |
| 6 | [TASK-00006 — Run One Reusable Local and Hosted Gate with Durable Unit Coverage](../tasks/00006-TASK.md) | [T-00010 — Establish Reusable Local and Hosted Verification](00010-TICKET.md) | done | [TASK-00005 — Prepare the Compose PHP Service for Reusable Verification](../tasks/00005-TASK.md) | https://github.com/johnnickell/project-symfony/pull/23 |
| 6 | [TASK-00039 — Assign Symfony backlog testing and evidence collection to the QA agent](../tasks/00039-TASK.md) | — | done | — | https://github.com/johnnickell/project-symfony/pull/84 |
| 6 | [TASK-00048 — Qualify Common 2 and AccessControl together in Symfony](../tasks/00048-TASK.md) | — | done | — | https://github.com/johnnickell/project-symfony/pull/105 |
| 7 | [TASK-00007 — Align Homepage Presentation and Owned PHP Conventions](../tasks/00007-TASK.md) | [T-00011 — Align Owned PHP and Homepage Presentation](00011-TICKET.md) | done | — | https://github.com/johnnickell/project-symfony/pull/25 |
| 7 | [TASK-00044 — Move fresh Symfony account installs to PostgreSQL](../tasks/00044-TASK.md) | [TICKET-00017 — Preserve account data and first-admin setup with Doctrine ORM](00017-TICKET.md) | done | [TASK-00016 — Move account persistence to Doctrine ORM without weakening writes](../tasks/00016-TASK.md) | https://github.com/johnnickell/project-symfony/pull/113 |
| 8 | [TASK-00008 — Align Behavioral Evidence and Symfony Diagnostics](../tasks/00008-TASK.md) | [T-00012 — Align Behavioral Tests and Framework Diagnostics](00012-TICKET.md) | done | [TASK-00007 — Align Homepage Presentation and Owned PHP Conventions](../tasks/00007-TASK.md) | https://github.com/johnnickell/project-symfony/pull/46 |
| 10 | [TASK-00010 — Adopt Symfony Flex and safe local web diagnostics](../tasks/00010-TASK.md) | [TICKET-00015 — Adopt standard Symfony setup and safe local web diagnostics](00015-TICKET.md) | done | — | https://github.com/johnnickell/project-symfony/pull/49 |
| 10 | [TASK-00043 — Adopt atomic Super Admin bootstrap in Symfony](../tasks/00043-TASK.md) | [TICKET-00017 — Preserve account data and first-admin setup with Doctrine ORM](00017-TICKET.md) | done | [TASK-00048 — Qualify Common 2 and AccessControl together in Symfony](../tasks/00048-TASK.md), [TASK-00044 — Move fresh Symfony account installs to PostgreSQL](../tasks/00044-TASK.md) | https://github.com/johnnickell/project-symfony/pull/114 |
| 11 | [TASK-00011 — Move the React workspace to client/](../tasks/00011-TASK.md) | [TICKET-00015 — Adopt standard Symfony setup and safe local web diagnostics](00015-TICKET.md) | done | — | https://github.com/johnnickell/project-symfony/pull/52 |
| 11 | [TASK-00050 — Organize Symfony HTTP Actions and Responders by API version and URL](../tasks/00050-TASK.md) | — | done | [TASK-00043 — Adopt atomic Super Admin bootstrap in Symfony](../tasks/00043-TASK.md) | https://github.com/johnnickell/project-symfony/pull/118 |
| 12 | [TASK-00051 — Simplify first administrator setup to one Symfony Console command](../tasks/00051-TASK.md) | — | done | [TASK-00043 — Adopt atomic Super Admin bootstrap in Symfony](../tasks/00043-TASK.md) | https://github.com/johnnickell/project-symfony/pull/121 |
| 14 | [TASK-00014 — Move the database layout without replaying migrations](../tasks/00014-TASK.md) | [TICKET-00016 — Prepare the isolated local runtime and database layout](00016-TICKET.md) | done | — | https://github.com/johnnickell/project-symfony/pull/54 |
| 15 | [TASK-00015 — Start two isolated HTTPS checkouts with private services](../tasks/00015-TASK.md) | [TICKET-00016 — Prepare the isolated local runtime and database layout](00016-TICKET.md) | done | — | https://github.com/johnnickell/project-symfony/pull/57 |
| 16 | [TASK-00016 — Move account persistence to Doctrine ORM without weakening writes](../tasks/00016-TASK.md) | [TICKET-00017 — Preserve account data and first-admin setup with Doctrine ORM](00017-TICKET.md) | done | — | https://github.com/johnnickell/project-symfony/pull/58 |
| 17 | [TASK-00017 — Prove first-admin setup resumes safely after interruption](../tasks/00017-TASK.md) | [TICKET-00017 — Preserve account data and first-admin setup with Doctrine ORM](00017-TICKET.md) | wontfix | [TASK-00016 — Move account persistence to Doctrine ORM without weakening writes](../tasks/00016-TASK.md) | — |
| 18 | [TASK-00018 — Move the existing account API to Symfony Security without changing its contract](../tasks/00018-TASK.md) | [TICKET-00018 — Preserve the account API behind Symfony Security](00018-TICKET.md) | done | — | https://github.com/johnnickell/project-symfony/pull/59 |
| 19 | [TASK-00019 — Recover pending account email with Symfony Scheduler](../tasks/00019-TASK.md) | [TICKET-00019 — Recover pending account email on a schedule](00019-TICKET.md) | done | — | https://github.com/johnnickell/project-symfony/pull/63 |
| — | [TASK-00003 — Require Patched PHP Runtimes](../tasks/00003-TASK.md) | — | done | — | https://github.com/johnnickell/project-symfony/pull/20 |
| — | [TASK-00009 — Integrate the packed shared account frontend with Symfony](../tasks/00009-TASK.md) | [TICKET-00014 — Run the shared account and administration UI against Symfony](00014-TICKET.md) | done | — | https://github.com/johnnickell/project-symfony/pull/40 |
| — | [TASK-00012 — Separate planning readiness from execution authorization](../tasks/00012-TASK.md) | — | done | — | https://github.com/johnnickell/project-symfony/pull/44 |
| — | [TASK-00013 — Isolate task worktrees from main Docker containers](../tasks/00013-TASK.md) | — | wontfix | — | — |
| — | [TASK-00024 — Remove the remaining Python dependency from Symfony tooling](../tasks/00024-TASK.md) | — | wontfix | [TASK-00015 — Start two isolated HTTPS checkouts with private services](../tasks/00015-TASK.md) | — |
| — | [TASK-00034 — Restore a durable Docker Compose name for the main Symfony checkout](../tasks/00034-TASK.md) | — | done | — | https://github.com/johnnickell/project-symfony/pull/73 |
<!-- /planning:closed -->

## Legacy Work Awaiting Authority

This is visibility, not a second execution frontier. Legacy identities and package gates remain unchanged.

<!-- planning:legacy -->
| Order | Record | Parent | Status | Blockers / gates | PR |
| --- | --- | --- | --- | --- | --- |
| — | [T-00004 — Prepare Fight Common 2.0 Migration](00004-TICKET.md) | [PRD-00002 — Fight Common 1.2 Adoption and Lean Quality Gate](../specs/00002-PRD.md) | ready-for-agent | — | — |
<!-- /planning:legacy -->

## Legacy Completion History

| Ticket | Parent PRD | Outcome |
|--------|------------|---------|
| [T-00007 — Establish the Lean Symfony Pre-Submit Quality Gate](00007-TICKET.md) | [PRD-00002](../specs/00002-PRD.md) | Replaced candidate certification with one Docker-backed build: released Fight Common 1.2, its installed PHPCS standard, exact Unit coverage, and retained Integration and Functional journeys. |
| [T-00005 — Establish the Canonical Symfony Pre-Submit Quality Gate](00005-TICKET.md) | [PRD-00002](../specs/00002-PRD.md) | Made `./bin/build` the single clean-clone local and hosted gate with Composer candidate validation, latest/lowest boot journeys, receipt authority, PHPCS, PHPStan, Deptrac, Rector, exact statement coverage, production installation, and the hardened two-service runtime. |
| [T-00006 — Re-certify Rewritten Fight Common Candidate](00006-TICKET.md) | [PRD-00002](../specs/00002-PRD.md) | Re-certified the tree-equivalent rewritten Fight Common candidate with fresh latest/lowest locks, receipt digests, and the canonical build. |
| [T-00003 — Establish the Symfony Complete Platform Profile](00003-TICKET.md) | [PRD-00002](../specs/00002-PRD.md) | Repaired PR #6 around adapter-owned entrypoints, explicit web middleware, private capability-scoped providers, interface-driven compiler-pass autoconfiguration with narrow lazy-service visibility and direct boundary proof, production-binding test exposure, durable locks, and exact receipt authority with no event-sourcing infrastructure. |
| [T-00002 — Establish the Full-Stack Symfony Web Foundation](00002-TICKET.md) | [PRD-00001](../specs/00001-PRD.md) | Added the Runtime-backed front controller, PHP configuration, Twig-rendered home page, and Compose-managed Nginx-to-PHP-FPM runtime. |
| [T-00001 — Establish the Canonical Symfony Starter Foundation](00001-TICKET.md) | [PRD-00001](../specs/00001-PRD.md) | Established canonical planning authority, Docker-backed Composer and PHPUnit commands, a `var/cache/<tool>` convention, scoped ignore rules, and a clean production-install check. |

Canonical completion evidence remains in the unchanged legacy records. Requirements needing decomposition or
closeout are visible in the [Roadmap planning frontier](../ROADMAP.md#planning-frontier), not these TASK rows.
