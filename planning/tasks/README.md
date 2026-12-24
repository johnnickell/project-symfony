# TASKs

TASKs own bounded implementation, verification, and independent acceptance. The
[existing Board](../tickets/BOARD.md) is the sole execution frontier; this index is not a second ranking authority.
Read [CONVENTIONS.md](../CONVENTIONS.md) and the actual TASK before execution.

<!-- planning:records -->
| Order | Record | Parent | Status | Blockers / gates | PR |
| --- | --- | --- | --- | --- | --- |
| 1 | [TASK-00001 — Activate the Three-Level Planning Lifecycle](00001-TASK.md) | [T-00008 — Adopt the Three-Level Planning Lifecycle](../tickets/00008-TICKET.md) | done | — | https://github.com/johnnickell/project-symfony/pull/15 |
| 1 | [TASK-00026 — Port Agent OS's guarded dependency removal to Symfony](00026-TASK.md) | — | done | — | https://github.com/johnnickell/project-symfony/pull/61 |
| 1 | [TASK-00027 — Use Fight's enrolled hostname for Symfony startup](00027-TASK.md) | — | done | — | https://github.com/johnnickell/project-symfony/pull/76 |
| 1 | [TASK-00028 — Qualify the Symfony PHP standards on a real entry point](00028-TASK.md) | — | done | — | https://github.com/johnnickell/project-symfony/pull/65 |
| 1 | [TASK-00029 — Refactor Symfony HTTP, console, mail and persistence adapters](00029-TASK.md) | [TICKET-00021 — Align the Symfony starter adapters with Fight conventions](../tickets/00021-TICKET.md) | done | — | https://github.com/johnnickell/project-symfony/pull/66 |
| 1 | [TASK-00038 — Verify Symfony teardown and distinguish missing binds from unreadable paths](00038-TASK.md) | — | wontfix | — | — |
| 1 | [TASK-00040 — Adopt shared PHP tools and verified Docker retirement in Symfony](00040-TASK.md) | — | done | — | https://github.com/johnnickell/project-symfony/pull/95 |
| 1 | [TASK-00041 — Refresh Symfony Docker CLI and FPM to PHP 8.5.14](00041-TASK.md) | — | done | — | https://github.com/johnnickell/project-symfony/pull/89 |
| 2 | [TASK-00002 — Codify Symfony Engineering and Independent Review Guidance](00002-TASK.md) | [T-00009 — Establish Engineering and Independent Review Standards](../tickets/00009-TICKET.md) | done | — | https://github.com/johnnickell/project-symfony/pull/19 |
| 2 | [TASK-00032 — Allow guarded Symfony finish outside the shared API mount](00032-TASK.md) | — | done | — | https://github.com/johnnickell/project-symfony/pull/83 |
| 2 | [TASK-00042 — Replace Symfony ingress inventory reads and guard enrolled finish](00042-TASK.md) | — | needs-info | [TASK-00040 — Adopt shared PHP tools and verified Docker retirement in Symfony](00040-TASK.md); execution authorization missing | — |
| 3 | [TASK-00049 — Adopt fight-project for new Symfony work and preserve existing runtimes](00049-TASK.md) | — | ready-for-human | [TASK-00040 — Adopt shared PHP tools and verified Docker retirement in Symfony](00040-TASK.md) | https://github.com/johnnickell/project-symfony/pull/111 |
| 4 | [TASK-00004 — Upgrade HttpFoundation and Enforce the Patched Baseline](00004-TASK.md) | [TICKET-00013 — Require a Patched Compatible HttpFoundation Baseline](../tickets/00013-TICKET.md) | done | — | https://github.com/johnnickell/project-symfony/pull/21 |
| 5 | [TASK-00005 — Prepare the Compose PHP Service for Reusable Verification](00005-TASK.md) | [T-00010 — Establish Reusable Local and Hosted Verification](../tickets/00010-TICKET.md) | done | — | https://github.com/johnnickell/project-symfony/pull/22 |
| 6 | [TASK-00006 — Run One Reusable Local and Hosted Gate with Durable Unit Coverage](00006-TASK.md) | [T-00010 — Establish Reusable Local and Hosted Verification](../tickets/00010-TICKET.md) | done | [TASK-00005 — Prepare the Compose PHP Service for Reusable Verification](00005-TASK.md) | https://github.com/johnnickell/project-symfony/pull/23 |
| 6 | [TASK-00039 — Assign Symfony backlog testing and evidence collection to the QA agent](00039-TASK.md) | — | done | — | https://github.com/johnnickell/project-symfony/pull/84 |
| 6 | [TASK-00048 — Qualify Common 2 and AccessControl together in Symfony](00048-TASK.md) | — | done | — | https://github.com/johnnickell/project-symfony/pull/105 |
| 7 | [TASK-00007 — Align Homepage Presentation and Owned PHP Conventions](00007-TASK.md) | [T-00011 — Align Owned PHP and Homepage Presentation](../tickets/00011-TICKET.md) | done | — | https://github.com/johnnickell/project-symfony/pull/25 |
| 7 | [TASK-00044 — Move fresh Symfony account installs to PostgreSQL](00044-TASK.md) | [TICKET-00017 — Preserve account data and first-admin setup with Doctrine ORM](../tickets/00017-TICKET.md) | ready-for-agent | [TASK-00016 — Move account persistence to Doctrine ORM without weakening writes](00016-TASK.md); execution authorization missing | — |
| 8 | [TASK-00008 — Align Behavioral Evidence and Symfony Diagnostics](00008-TASK.md) | [T-00012 — Align Behavioral Tests and Framework Diagnostics](../tickets/00012-TICKET.md) | done | [TASK-00007 — Align Homepage Presentation and Owned PHP Conventions](00007-TASK.md) | https://github.com/johnnickell/project-symfony/pull/46 |
| 10 | [TASK-00010 — Adopt Symfony Flex and safe local web diagnostics](00010-TASK.md) | [TICKET-00015 — Adopt standard Symfony setup and safe local web diagnostics](../tickets/00015-TICKET.md) | done | — | https://github.com/johnnickell/project-symfony/pull/49 |
| 10 | [TASK-00043 — Qualify and adopt atomic Super Admin bootstrap in Symfony](00043-TASK.md) | [TICKET-00017 — Preserve account data and first-admin setup with Doctrine ORM](../tickets/00017-TICKET.md) | ready-for-agent | [TASK-00048 — Qualify Common 2 and AccessControl together in Symfony](00048-TASK.md); execution authorization missing | — |
| 11 | [TASK-00011 — Move the React workspace to client/](00011-TASK.md) | [TICKET-00015 — Adopt standard Symfony setup and safe local web diagnostics](../tickets/00015-TICKET.md) | done | — | https://github.com/johnnickell/project-symfony/pull/52 |
| 11 | [TASK-00030 — Complete the Symfony HTTP adapter conventions](00030-TASK.md) | [TICKET-00022 — Make Symfony HTTP contracts explicit without changing the wire](../tickets/00022-TICKET.md) | ready-for-agent | —; execution authorization missing | — |
| 12 | [TASK-00031 — Move the TASK Board to planning/tasks and adopt the Agent OS layout](00031-TASK.md) | — | ready-for-agent | —; execution authorization missing | — |
| 13 | [TASK-00035 — Keep Symfony run evidence in its owning workspace](00035-TASK.md) | — | ready-for-agent | [TASK-00032 — Allow guarded Symfony finish outside the shared API mount](00032-TASK.md); execution authorization missing | — |
| 14 | [TASK-00014 — Move the database layout without replaying migrations](00014-TASK.md) | [TICKET-00016 — Prepare the isolated local runtime and database layout](../tickets/00016-TICKET.md) | done | — | https://github.com/johnnickell/project-symfony/pull/54 |
| 15 | [TASK-00015 — Start two isolated HTTPS checkouts with private services](00015-TASK.md) | [TICKET-00016 — Prepare the isolated local runtime and database layout](../tickets/00016-TICKET.md) | done | — | https://github.com/johnnickell/project-symfony/pull/57 |
| 16 | [TASK-00016 — Move account persistence to Doctrine ORM without weakening writes](00016-TASK.md) | [TICKET-00017 — Preserve account data and first-admin setup with Doctrine ORM](../tickets/00017-TICKET.md) | done | — | https://github.com/johnnickell/project-symfony/pull/58 |
| 17 | [TASK-00017 — Prove first-admin setup resumes safely after interruption](00017-TASK.md) | [TICKET-00017 — Preserve account data and first-admin setup with Doctrine ORM](../tickets/00017-TICKET.md) | wontfix | [TASK-00016 — Move account persistence to Doctrine ORM without weakening writes](00016-TASK.md) | — |
| 18 | [TASK-00018 — Move the existing account API to Symfony Security without changing its contract](00018-TASK.md) | [TICKET-00018 — Preserve the account API behind Symfony Security](../tickets/00018-TICKET.md) | done | — | https://github.com/johnnickell/project-symfony/pull/59 |
| 19 | [TASK-00019 — Recover pending account email with Symfony Scheduler](00019-TASK.md) | [TICKET-00019 — Recover pending account email on a schedule](../tickets/00019-TICKET.md) | done | — | https://github.com/johnnickell/project-symfony/pull/63 |
| 20 | [TASK-00020 — Qualify private Mercure subscriptions before publishing account data](00020-TASK.md) | [TICKET-00020 — Refresh account views through private Mercure events](../tickets/00020-TICKET.md) | ready-for-agent | —; execution authorization missing | — |
| 21 | [TASK-00021 — Publish approved account events and refresh authorized views](00021-TASK.md) | [TICKET-00020 — Refresh account views through private Mercure events](../tickets/00020-TICKET.md) | needs-info | [TASK-00020 — Qualify private Mercure subscriptions before publishing account data](00020-TASK.md); execution authorization missing; unfinished TASK-00020 | — |
| — | [TASK-00003 — Require Patched PHP Runtimes](00003-TASK.md) | — | done | — | https://github.com/johnnickell/project-symfony/pull/20 |
| — | [TASK-00009 — Integrate the packed shared account frontend with Symfony](00009-TASK.md) | [TICKET-00014 — Run the shared account and administration UI against Symfony](../tickets/00014-TICKET.md) | done | — | https://github.com/johnnickell/project-symfony/pull/40 |
| — | [TASK-00012 — Separate planning readiness from execution authorization](00012-TASK.md) | — | done | — | https://github.com/johnnickell/project-symfony/pull/44 |
| — | [TASK-00013 — Isolate task worktrees from main Docker containers](00013-TASK.md) | — | wontfix | — | — |
| — | [TASK-00022 — Open checkout-local mail from the sidebar over Fight ingress](00022-TASK.md) | — | ready-for-agent | —; execution authorization missing | — |
| — | [TASK-00023 — Keep Symfony account capabilities available with deploy-supplied configuration](00023-TASK.md) | — | needs-triage | —; execution authorization missing | — |
| — | [TASK-00024 — Remove the remaining Python dependency from Symfony tooling](00024-TASK.md) | — | wontfix | [TASK-00015 — Start two isolated HTTPS checkouts with private services](00015-TASK.md) | — |
| — | [TASK-00025 — Keep Symfony account navigation in one React document](00025-TASK.md) | — | ready-for-agent | [TASK-00029 — Refactor Symfony HTTP, console, mail and persistence adapters](00029-TASK.md); execution authorization missing | — |
| — | [TASK-00033 — Verify enrolled Symfony primary startup with disposable state](00033-TASK.md) | — | ready-for-agent | [TASK-00027 — Use Fight's enrolled hostname for Symfony startup](00027-TASK.md), [TASK-00032 — Allow guarded Symfony finish outside the shared API mount](00032-TASK.md); execution authorization missing | — |
| — | [TASK-00034 — Restore a durable Docker Compose name for the main Symfony checkout](00034-TASK.md) | — | done | — | https://github.com/johnnickell/project-symfony/pull/73 |
| — | [TASK-00036 — Retire the Symfony file backlog at hosted activation](00036-TASK.md) | — | needs-info | [TASK-00032 — Allow guarded Symfony finish outside the shared API mount](00032-TASK.md); execution authorization missing | — |
| — | [TASK-00037 — Reconcile historical Symfony run evidence](00037-TASK.md) | — | ready-for-agent | [TASK-00035 — Keep Symfony run evidence in its owning workspace](00035-TASK.md); execution authorization missing; unfinished TASK-00035 | — |
| — | [TASK-00045 — Reduce Symfony's mandatory agent reading and remove the stale Pi selection gate](00045-TASK.md) | — | ready-for-agent | —; execution authorization missing | — |
| — | [TASK-00046 — Make Symfony setup and architecture guidance match the current starter](00046-TASK.md) | — | ready-for-agent | —; execution authorization missing | — |
| — | [TASK-00047 — Separate current Symfony planning guidance from preserved history](00047-TASK.md) | — | ready-for-agent | —; execution authorization missing | — |
<!-- /planning:records -->

TASK-00001 completed the bootstrap and [verified cutover](00001-TASK.md#cutover-and-closeout). General routing now
uses the active [lifecycle control](../README.md#cutover-control). Use [_TASK_TEMPLATE.md](_TASK_TEMPLATE.md) for
subsequent approved work and inspect live/archive identities before allocating IDs. New records do not authorize
themselves; each implementation still needs explicit scope and execution authority.
