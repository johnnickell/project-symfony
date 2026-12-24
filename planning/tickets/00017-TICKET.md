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

Use Symfony-owned Doctrine ORM with XML mappings and an EntityManager-backed `TransactionalUnitOfWork` without weakening existing account writes, audit or invitation-led first-admin recovery. The starters target PostgreSQL only. Keep the persistence guarantees from the accepted [WF-004 contract](../wayfinder/tickets/WF-004-doctrine-persistence-bootstrap-contract.md#resolution), but replace its staged MySQL bootstrap requirement with atomic bootstrap and exact recovery on PostgreSQL.

## Use cases and contracts

- Map the supported account data while honoring the released repositories, identities, authority counters, revisions, references and grant generations. Hold exact-state and reference checks through the owning commit. Targeted DBAL operations may remain where needed; coupled state and audit use the EntityManager's actual connection and transaction.
- A confirmed local operator dispatches the shared `BootstrapSuperAdmin` command. On PostgreSQL, hold the installation guard through one commit for the pending User, both Role memberships, marked activation grant and permanent bootstrap evidence. Start delivery only after commit.
- Distinguish expected refusal, confirmed rollback and an uncertain commit. After uncertainty, retain the original User ID and inspect that attempt through authorized package reads and guarded persistence when needed; do not replay blindly. Recover only the exact eligible invitation generation for that User. Bootstrap completion is not delivery or activation; no new success event or public audit read is needed.

## Scope and exclusions

Keep package source untouched and the existing account HTTP contract intact. No first-user HTTP route, credentials in seeds, general managed-policy UI, or blanket transaction-time permission rechecks. Preserve the current slice's operation-specific safeguards.

## Acceptance criteria

- [ ] On the PostgreSQL account store, verify that coupled Doctrine writes and enabled audit commit or roll back together and that separate admission counters keep their independent commit behavior. Verify the approved schema, migration history and data disposition. Retain the original [TASK-00016](../tasks/00016-TASK.md) evidence for its MySQL subject; it does not qualify the PostgreSQL store.
- [ ] Use two real connections to exercise both relevant writer orders. Verify exact stored state and live reference protection, no writes on refusal, and truthful reporting of uncertain commits.
- [ ] Verify atomic bootstrap and exact recovery under [TASK-00043](../tasks/00043-TASK.md), including a single complete committed outcome under contention, no delivery on rollback, a safe rerun after confirmed rollback, and no repeat bootstrap after commit. No staged MySQL re-entry proof is required.

## Dependencies and verification

Keep the checkout isolation and foundation requirement from [TICKET-00016](00016-TICKET.md). [TASK-00044](../tasks/00044-TASK.md) owns the account-store transition for fresh PostgreSQL installs only. Existing MySQL installations and data remain untouched. [TASK-00043](../tasks/00043-TASK.md) can qualify atomic bootstrap on disposable PostgreSQL before that transition, but the operator procedure stays unchanged until both qualification and transition verification pass. Normal build, independent Review and applicable QA remain required.

## Implementation TASKs

<!-- planning:children -->
| Order | Record | Parent | Status | Blockers / gates | PR |
| --- | --- | --- | --- | --- | --- |
| 7 | [TASK-00044 — Move fresh Symfony account installs to PostgreSQL](../tasks/00044-TASK.md) | [TICKET-00017 — Preserve account data and first-admin setup with Doctrine ORM](00017-TICKET.md) | ready-for-agent | [TASK-00016 — Move account persistence to Doctrine ORM without weakening writes](../tasks/00016-TASK.md); execution authorization missing | — |
| 10 | [TASK-00043 — Adopt atomic Super Admin bootstrap in Symfony](../tasks/00043-TASK.md) | [TICKET-00017 — Preserve account data and first-admin setup with Doctrine ORM](00017-TICKET.md) | ready-for-agent | [TASK-00048 — Qualify Common 2 and AccessControl together in Symfony](../tasks/00048-TASK.md), [TASK-00044 — Move fresh Symfony account installs to PostgreSQL](../tasks/00044-TASK.md); execution authorization missing; unfinished TASK-00044 | — |
| 16 | [TASK-00016 — Move account persistence to Doctrine ORM without weakening writes](../tasks/00016-TASK.md) | [TICKET-00017 — Preserve account data and first-admin setup with Doctrine ORM](00017-TICKET.md) | done | — | https://github.com/johnnickell/project-symfony/pull/58 |
| 17 | [TASK-00017 — Prove first-admin setup resumes safely after interruption](../tasks/00017-TASK.md) | [TICKET-00017 — Preserve account data and first-admin setup with Doctrine ORM](00017-TICKET.md) | wontfix | [TASK-00016 — Move account persistence to Doctrine ORM without weakening writes](../tasks/00016-TASK.md) | — |
<!-- /planning:children -->

## Progress and closeout

The original approved split was [TASK-00016](../tasks/00016-TASK.md) for the ORM cutover, then
[TASK-00017](../tasks/00017-TASK.md) for staged first-admin re-entry on MySQL. The PostgreSQL-only decision supersedes
that second slice. TASK-00017 closed without execution or acceptance; [TASK-00043](../tasks/00043-TASK.md) owns its
replacement. TASK-00016 and its historical evidence are unchanged.
