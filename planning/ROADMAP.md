# Roadmap

## Current release priority

Start with [TASK-00044](tasks/00044-TASK.md) for fresh PostgreSQL installs. Then wire Symfony Console in [TASK-00043](tasks/00043-TASK.md).

Use Common v2.0.0 and AccessControl v0.13.0 together in the [BootstrapSuperAdmin implementation](tasks/00043-TASK.md).
Symfony goes first. Each host tests its native command as it ships. A separate qualification TASK or a
cross-host evidence report is no longer required. Existing database and authorization boundaries still apply.

Follow the [AccessControl feature sequence](https://github.com/johnnickell/fight-access-control/blob/develop/planning/epics/00022-EPIC.md)
one operation at a time through v1.0.0. Next come invitations and activation. Create work only for a real gap.
The Board reflects this reset. Earlier queues and release sequencing below are historical.

[Land closeout](CONVENTIONS.md#publication-closeout) owns exact live subject validation and eligible local retirement.
The [Board observation](tickets/BOARD.md#now) preserves the historical integration facts.
PR #15/#19/#20/#21/#22/#23/#25 publication checkpoints are preserved history; those subjects are verified
merged/integrated and request no merge or historical requery. Planning and unrelated qualification holds remain.

## AccessControl adoption sequence

1. Use the [package-pair assessment](tasks/00048-TASK.md#migration-handoff-for-task-00043) to resolve the Symfony wiring blocker in TASK-00043 before bootstrap cutover. Keep Symfony's [HTTP contract cleanup](tasks/00030-TASK.md) and [private subscription qualification](tasks/00020-TASK.md) separate from product adoption: neither changes account behavior or authorizes publication of account events. [Fresh PostgreSQL setup](tasks/00044-TASK.md) can proceed independently using fixture accounts. None of these records grants execution authority.
2. Make [atomic Super Admin bootstrap](tasks/00043-TASK.md) the first product cutover. Independently qualify the exact installable Fight AccessControl candidate on disposable PostgreSQL. Hand its pin and Symfony qualification evidence to the other starters; they do not need to wait for Symfony to switch its operator procedure. Symfony switches only after its own qualification and the fresh PostgreSQL transition both pass. Existing installs and procedures stay intact until the relevant parity checks pass.
3. Pair each later use-case adoption with the owning Fight AccessControl implementation. Keep native routes, bindings, persistence and presentation with Symfony. Hold [real account-event publication](tasks/00021-TASK.md) until bootstrap cutover and the matching upstream contracts and event/audience decisions are verified. Change existing behavior only when the replacement qualifies; do not close a local requirement merely because upstream has a plan.

## In progress

<!-- planning:epics -->
| Order | Record | Parent | Status | Blockers / gates | PR |
| --- | --- | --- | --- | --- | --- |
| — | [EPIC-00001 — Align Symfony Engineering Standards and Delivery](epics/00001-EPIC.md) | — | done | — | — |
| — | [EPIC-00002 — Remediate Symfony HttpFoundation CVE-2026-108082](epics/00002-EPIC.md) | — | done | — | — |
| — | [EPIC-00003 — Qualify Symfony as a consumer of the shared account frontend](epics/00003-EPIC.md) | — | done | — | — |
| — | [EPIC-00004 — Adopt Symfony Flex and local web diagnostics](epics/00004-EPIC.md) | — | done | — | — |
| — | [EPIC-00005 — Complete AccessControl for the Symfony project template](epics/00005-EPIC.md) | — | ready-for-agent | — | — |
<!-- /planning:epics -->

[PRD-00002](specs/00002-PRD.md) remains the continuing legacy authority for the adopted lean gate. The separate Common 2 migration is not part of the current baseline.

## Standalone security repair

[TASK-00003 — Require Patched PHP Runtimes](tasks/00003-TASK.md) has independent Review acceptance and applicable
QA PASS, and is published for human review and merge as [PR #20](https://github.com/johnnickell/project-symfony/pull/20).
This PHP-only repair does not implement WF-002's broader topology or grant production authority.

## Symfony advisory remediation

[EPIC-00002 — Remediate Symfony HttpFoundation CVE-2026-108082](epics/00002-EPIC.md) is approved for a bounded
upgrade to the latest compatible stable HttpFoundation release, with a resolution floor of 8.1.9. John accepted
[TICKET-00013](tickets/00013-TICKET.md) and its single implementation [TASK-00004](tasks/00004-TASK.md), selected the
main checkout, and invoked Build TASK-00004. The completed delivery is published for human review/merge as
[PR #21](https://github.com/johnnickell/project-symfony/pull/21). This is separate from TASK-00003's PHP repair
and EPIC-00001's unfinished alignment planning, with no deployment authority implied.

## Route to 1.0

1. Human review/merge of [TASK-00002](tasks/00002-TASK.md)'s
   [PR #19](https://github.com/johnnickell/project-symfony/pull/19) is next; [T-00009](tickets/00009-TICKET.md) is complete.
   John accepted [T-00010](tickets/00010-TICKET.md)'s complete decomposition into
   [TASK-00005](tasks/00005-TASK.md) (preparation), then [TASK-00006](tasks/00006-TASK.md) (local/hosted gate and
   durable Unit coverage). TASK-00005 is independently accepted with applicable QA passed and merged as
   [PR #22](https://github.com/johnnickell/project-symfony/pull/22). TASK-00006 is independently accepted with
   applicable QA passed and published for human review/merge as
   [PR #23](https://github.com/johnnickell/project-symfony/pull/23). John accepted
   [TASK-00007](tasks/00007-TASK.md) as [T-00011](tickets/00011-TICKET.md)'s complete decomposition.
   T-00011 is complete: TASK-00007 is independently accepted with applicable QA passed and is published for
   human review/merge as [PR #25](https://github.com/johnnickell/project-symfony/pull/25).
   John also accepted [TASK-00008](tasks/00008-TASK.md)
   as [T-00012](tickets/00012-TICKET.md)'s complete decomposition, without execution authority at that checkpoint.
2. Follow the retained requirement dependencies for gate/coverage and existing presentation/testing alignment.
   Preserve exact Unit coverage and separate local/hosted evidence. This is unversioned foundation work, not
   release authority or the complete AccessControl starter handoff.
3. Revisit 2.0 only after Fight Common publishes its migration authority. T-00004 continues under legacy rules.

## Planning Frontier

These are decomposition/closeout decisions, not executable TASKs. Parent requirements and real blockers remain
visible while the [Work Board](tickets/BOARD.md) owns execution and the immediate human decision.

No decomposition or parent-closeout decision remains for [EPIC-00001](epics/00001-EPIC.md).
T-00011 is complete through TASK-00007, which was independently accepted with applicable QA passed and published
for human review/merge as [PR #25](https://github.com/johnnickell/project-symfony/pull/25). The
[Board](tickets/BOARD.md) shows current TASK status.
The separate AccessControl [Wayfinder handoff](wayfinder/symfony-access-control-application-map.md#implementation-handoff)
has been approved and recorded as [EPIC-00005 — Complete AccessControl for the Symfony project template](epics/00005-EPIC.md).
No decomposition remains for this scope. The [adapter standards refactor](tickets/00021-TICKET.md) is complete;
[the HTTP contract follow-up](tickets/00022-TICKET.md) is planned as [TASK-00030](tasks/00030-TASK.md).
Use the [Work Board](tickets/BOARD.md) for current execution status.

<!-- planning:frontier -->
None.
<!-- /planning:frontier -->

## Completed / Released

The governed Symfony Starter Foundation is complete: T-00001 and T-00002 have successful repository-local and hosted `./bin/build` receipts.

Three-level planning adoption is complete under [T-00008](tickets/00008-TICKET.md#explicit-closeout-review):
TASK-00001 has independent acceptance, PR #14's implementation is merged, and the authorized lifecycle cutover is
recorded. [T-00009](tickets/00009-TICKET.md) is also complete through [TASK-00002](tasks/00002-TASK.md).
[EPIC-00001](epics/00001-EPIC.md) is complete. This is not a release.
