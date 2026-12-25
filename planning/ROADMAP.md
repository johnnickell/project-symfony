# Roadmap

## Current release priority

Fresh PostgreSQL installs were delivered in [TASK-00044](tasks/00044-TASK.md). [TASK-00043](tasks/00043-TASK.md) owns the next Symfony Console cutover and still needs execution authorization.

Use Common v2.0.0 and AccessControl v0.13.0 together in the [BootstrapSuperAdmin implementation](tasks/00043-TASK.md).
Symfony goes first. Each host tests its native command as it ships. A separate qualification TASK or a
cross-host evidence report is no longer required. Existing database and authorization boundaries still apply.

Follow the [AccessControl feature sequence](https://github.com/johnnickell/fight-access-control/blob/develop/planning/epics/00022-EPIC.md)
one operation at a time through v1.0.0. Next come invitations and activation. Create work only for a real gap.

[Previous release plan and decisions](https://github.com/johnnickell/project-symfony/blob/fe3f490b8bbd93d336946ed1bc56bd481838544d/planning/ROADMAP.md)

## EPIC status

<!-- planning:epics -->
| Order | Record | Parent | Status | Blockers / gates | PR |
| --- | --- | --- | --- | --- | --- |
| — | [EPIC-00001 — Align Symfony Engineering Standards and Delivery](epics/00001-EPIC.md) | — | done | — | — |
| — | [EPIC-00002 — Remediate Symfony HttpFoundation CVE-2026-108082](epics/00002-EPIC.md) | — | done | — | — |
| — | [EPIC-00003 — Qualify Symfony as a consumer of the shared account frontend](epics/00003-EPIC.md) | — | done | — | — |
| — | [EPIC-00004 — Adopt Symfony Flex and local web diagnostics](epics/00004-EPIC.md) | — | done | — | — |
| — | [EPIC-00005 — Complete AccessControl for the Symfony project template](epics/00005-EPIC.md) | — | ready-for-agent | — | — |
<!-- /planning:epics -->

## Planning Frontier

<!-- planning:frontier -->
None.
<!-- /planning:frontier -->

## Completed / Released

The governed Symfony Starter Foundation is complete: T-00001 and T-00002 have successful repository-local and hosted `./bin/build` receipts.

Three-level planning adoption is complete under [T-00008](tickets/00008-TICKET.md#explicit-closeout-review):
TASK-00001 has independent acceptance, PR #14's implementation is merged, and the authorized lifecycle cutover is
recorded. [T-00009](tickets/00009-TICKET.md) is also complete through [TASK-00002](tasks/00002-TASK.md).
[EPIC-00001](epics/00001-EPIC.md) is complete. This is not a release.
