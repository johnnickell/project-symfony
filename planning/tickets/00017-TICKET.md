---
id: TICKET-00017
epic: EPIC-00005
title: Preserve account data and first-admin setup with Doctrine ORM
status: ready-for-agent
approved: yes
blocked_by: TICKET-00016
---

# Preserve account data and first-admin setup with Doctrine ORM

## Outcome

Use Symfony-owned Doctrine ORM with XML mappings and an EntityManager-backed `TransactionalUnitOfWork` without weakening existing account writes, audit or invitation-led first-admin recovery. Follow the accepted [WF-004 contract](../wayfinder/tickets/WF-004-doctrine-persistence-bootstrap-contract.md#resolution).

## Use cases and contracts

- Map the supported account data while honoring the released repositories, identities, authority counters, revisions, references and grant generations. Hold exact-state and reference checks through the owning commit. Targeted DBAL operations may remain where needed; coupled state and audit use the EntityManager's actual connection and transaction.
- With an explicit confirmation and configured local address, bootstrap uses one reservation for the intended administrator. Invitation and assignment use the configured package commands and independent commits; re-entry checks committed User, grant and audit correlation before skipping or resuming a step. Deny an unrelated address or mismatched progress.
- Distinguish expected state conflicts, internal faults, and unknown commit outcomes. An uncertain result requires authorized inspection, not blind replay. Bootstrap completion is not delivery or activation; no new success event or public audit read is needed.

## Scope and exclusions

Keep package source untouched and the existing account HTTP contract intact. No first-user HTTP route, credentials in seeds, general managed-policy UI, or blanket transaction-time permission rechecks. Preserve the current slice's operation-specific safeguards.

## Acceptance criteria

- [ ] On isolated MySQL, writes and enabled audit commit or roll back together; separate admission counters retain their independent commit behavior.
- [ ] Two connections exercise both relevant writer orders, checking exact stored state and live reference protection. Rejections do not mutate protected state; uncertain commits are reported as uncertain.
- [ ] Verify schema/history compatibility and bootstrap re-entry after each independent commit. It resumes the reserved identity without issuing a second invitation after confirmed progress.

## Dependencies and verification

Use the layout and isolated database in [TICKET-00016](00016-TICKET.md). Qualify on real connections and isolated data in addition to focused package-port and owned code tests. Normal build, independent Review and applicable QA remain required.

## Implementation TASKs

<!-- planning:children -->
| Order | Record | Parent | Status | Blockers / gates | PR |
| --- | --- | --- | --- | --- | --- |
| 16 | [TASK-00016 — Move account persistence to Doctrine ORM without weakening writes](../tasks/00016-TASK.md) | [TICKET-00017 — Preserve account data and first-admin setup with Doctrine ORM](00017-TICKET.md) | ready-for-agent | —; execution authorization missing; unfinished TICKET-00016 | — |
| 17 | [TASK-00017 — Prove first-admin setup resumes safely after interruption](../tasks/00017-TASK.md) | [TICKET-00017 — Preserve account data and first-admin setup with Doctrine ORM](00017-TICKET.md) | ready-for-agent | [TASK-00016 — Move account persistence to Doctrine ORM without weakening writes](../tasks/00016-TASK.md); execution authorization missing; unfinished TASK-00016; unfinished TICKET-00016 | — |
<!-- /planning:children -->

## Progress and closeout

John approved the complete two-TASK split: [TASK-00016](../tasks/00016-TASK.md) for the ORM cutover, then
[TASK-00017](../tasks/00017-TASK.md) for first-admin re-entry against the new persistence path. Both await execution
authorization and checkout selection.
