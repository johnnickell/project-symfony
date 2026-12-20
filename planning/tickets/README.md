# TICKETs and Legacy Tickets

New TICKETs own approved requirements, not one-PR implementation. They link directly to an EPIC; TASKs own execution
and independent acceptance. See [CONVENTIONS.md](../CONVENTIONS.md) and the sole [Work Board](BOARD.md).

T-00001 through T-00007 remain legacy PRD-parented executable records. T-00008 through T-00012 retain their original
IDs as transitional requirements under EPIC-00001. New requirements use TICKET-NNNNN starting at the next unused
number across live and archive ticket files. No legacy identity is reused, renamed, or reinterpreted.

<!-- planning:records -->
| Order | Record | Parent | Status | Blockers / gates | PR |
| --- | --- | --- | --- | --- | --- |
| — | [T-00001 — Establish the Canonical Symfony Starter Foundation](00001-TICKET.md) | [PRD-00001 — Symfony Starter Product and Walking-Slice Acceptance](../specs/00001-PRD.md) | done | — | — |
| — | [T-00002 — Establish the Full-Stack Symfony Web Foundation](00002-TICKET.md) | [PRD-00001 — Symfony Starter Product and Walking-Slice Acceptance](../specs/00001-PRD.md) | done | — | — |
| — | [T-00003 — Establish the Symfony Complete Platform Profile](00003-TICKET.md) | [PRD-00002 — Fight Common 1.2 Adoption and Lean Quality Gate](../specs/00002-PRD.md) | done | — | — |
| — | [T-00004 — Prepare Fight Common 2.0 Migration](00004-TICKET.md) | [PRD-00002 — Fight Common 1.2 Adoption and Lean Quality Gate](../specs/00002-PRD.md) | ready-for-agent | — | — |
| — | [T-00005 — Establish the Canonical Symfony Pre-Submit Quality Gate](00005-TICKET.md) | [PRD-00002 — Fight Common 1.2 Adoption and Lean Quality Gate](../specs/00002-PRD.md) | done | — | — |
| — | [T-00006 — Re-certify Rewritten Fight Common Candidate](00006-TICKET.md) | [PRD-00002 — Fight Common 1.2 Adoption and Lean Quality Gate](../specs/00002-PRD.md) | done | — | — |
| — | [T-00007 — Establish the Lean Symfony Pre-Submit Quality Gate](00007-TICKET.md) | [PRD-00002 — Fight Common 1.2 Adoption and Lean Quality Gate](../specs/00002-PRD.md) | done | — | — |
| — | [T-00008 — Adopt the Three-Level Planning Lifecycle](00008-TICKET.md) | [EPIC-00001 — Align Symfony Engineering Standards and Delivery](../epics/00001-EPIC.md) | done | — | — |
| — | [T-00009 — Establish Engineering and Independent Review Standards](00009-TICKET.md) | [EPIC-00001 — Align Symfony Engineering Standards and Delivery](../epics/00001-EPIC.md) | done | [T-00008 — Adopt the Three-Level Planning Lifecycle](00008-TICKET.md) | — |
| — | [T-00010 — Establish Reusable Local and Hosted Verification](00010-TICKET.md) | [EPIC-00001 — Align Symfony Engineering Standards and Delivery](../epics/00001-EPIC.md) | done | [T-00009 — Establish Engineering and Independent Review Standards](00009-TICKET.md) | — |
| — | [T-00011 — Align Owned PHP and Homepage Presentation](00011-TICKET.md) | [EPIC-00001 — Align Symfony Engineering Standards and Delivery](../epics/00001-EPIC.md) | done | [T-00009 — Establish Engineering and Independent Review Standards](00009-TICKET.md), [T-00010 — Establish Reusable Local and Hosted Verification](00010-TICKET.md) | — |
| — | [T-00012 — Align Behavioral Tests and Framework Diagnostics](00012-TICKET.md) | [EPIC-00001 — Align Symfony Engineering Standards and Delivery](../epics/00001-EPIC.md) | done | [T-00010 — Establish Reusable Local and Hosted Verification](00010-TICKET.md), [T-00011 — Align Owned PHP and Homepage Presentation](00011-TICKET.md) | — |
| — | [TICKET-00013 — Require a Patched Compatible HttpFoundation Baseline](00013-TICKET.md) | [EPIC-00002 — Remediate Symfony HttpFoundation CVE-2026-108082](../epics/00002-EPIC.md) | done | — | — |
| — | [TICKET-00014 — Run the shared account and administration UI against Symfony](00014-TICKET.md) | [EPIC-00003 — Qualify Symfony as a consumer of the shared account frontend](../epics/00003-EPIC.md) | done | — | — |
| — | [TICKET-00015 — Adopt standard Symfony setup and safe local web diagnostics](00015-TICKET.md) | [EPIC-00004 — Adopt Symfony Flex and local web diagnostics](../epics/00004-EPIC.md) | done | — | — |
| — | [TICKET-00016 — Prepare the isolated local runtime and database layout](00016-TICKET.md) | [EPIC-00005 — Complete AccessControl for the Symfony project template](../epics/00005-EPIC.md) | done | [TICKET-00015 — Adopt standard Symfony setup and safe local web diagnostics](00015-TICKET.md) | — |
| — | [TICKET-00017 — Preserve account data and first-admin setup with Doctrine ORM](00017-TICKET.md) | [EPIC-00005 — Complete AccessControl for the Symfony project template](../epics/00005-EPIC.md) | ready-for-agent | [TICKET-00016 — Prepare the isolated local runtime and database layout](00016-TICKET.md) | — |
| — | [TICKET-00018 — Preserve the account API behind Symfony Security](00018-TICKET.md) | [EPIC-00005 — Complete AccessControl for the Symfony project template](../epics/00005-EPIC.md) | done | — | — |
| — | [TICKET-00019 — Recover pending account email on a schedule](00019-TICKET.md) | [EPIC-00005 — Complete AccessControl for the Symfony project template](../epics/00005-EPIC.md) | done | — | — |
| — | [TICKET-00020 — Refresh account views through private Mercure events](00020-TICKET.md) | [EPIC-00005 — Complete AccessControl for the Symfony project template](../epics/00005-EPIC.md) | ready-for-agent | [TICKET-00016 — Prepare the isolated local runtime and database layout](00016-TICKET.md) | — |
| — | [TICKET-00021 — Align the Symfony starter adapters with Fight conventions](00021-TICKET.md) | [EPIC-00005 — Complete AccessControl for the Symfony project template](../epics/00005-EPIC.md) | done | — | — |
| — | [TICKET-00022 — Make Symfony HTTP contracts explicit without changing the wire](00022-TICKET.md) | [EPIC-00005 — Complete AccessControl for the Symfony project template](../epics/00005-EPIC.md) | ready-for-agent | — | — |
<!-- /planning:records -->

[T-00008](00008-TICKET.md#explicit-closeout-review) completed TASK-00001's authorized bootstrap and verified
cutover. T-00009 is now available for TASK decomposition, not execution as a requirement. Requirement approval is
separate from execution authority. T-00004 continues under legacy rules with its unmet package gate and PRD-00002
parent intact; no successor or archive operation is implied.
