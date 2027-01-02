# TASKs

TASKs own bounded implementation, verification, and independent acceptance. The
[existing Board](BOARD.md) is the sole execution frontier; this index is not a second ranking authority.
Read [CONVENTIONS.md](../CONVENTIONS.md) and the actual TASK before execution.

<!-- planning:records -->
| Order | Record | Parent | Status | Blockers / gates | PR |
| --- | --- | --- | --- | --- | --- |
| 1 | [TASK-00052 — Restrict Symfony bootstrap to the first User and align recovery](00052-TASK.md) | — | done | — | https://github.com/johnnickell/project-symfony/pull/126 |
| — | [TASK-00053 — Adopt atomic ordinary invitations in Symfony](00053-TASK.md) | — | ready-for-human | —; execution authorization missing | — |
| — | [TASK-00054 — Scope Symfony invitation delivery status to the exact pending invitation](00054-TASK.md) | — | ready-for-human | —; execution authorization missing | — |
<!-- /planning:records -->

TASK-00001 completed the bootstrap and [verified cutover](archive/00001-TASK.md#cutover-and-closeout). General routing now
uses the active [lifecycle control](../README.md#cutover-control). Use [_TASK_TEMPLATE.md](_TASK_TEMPLATE.md) for
subsequent approved work and inspect live/archive identities before allocating IDs. New records do not authorize
themselves; each implementation still needs explicit scope and execution authority.
