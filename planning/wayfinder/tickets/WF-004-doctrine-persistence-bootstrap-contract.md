# WF-004 — Doctrine Persistence and Bootstrap Contract

**Labels:** `wayfinder:prototype`
**Mode:** HITL
**Status:** Closed
**Gate:** Satisfied; John approved the database layout and the persistence and first-admin baseline.
**Map:** [Symfony AccessControl Starter Application](../symfony-access-control-application-map.md)
**Depends on:** WF-001, WF-002

## Question

How should this project own Doctrine persistence and initial administration while preserving package semantics,
transactional integrity, concurrency safety, and repeatable local setup?

## Must decide

- Define project-owned Doctrine mappings, records, repositories, type conversions, indexes, and migration
  authority for every released persistence port the starter composes.
- Define transaction boundaries, compare-and-save or optimistic/pessimistic concurrency behavior, unique-conflict
  handling, rollback guarantees, and audit atomicity.
- Define managed-policy reconciliation ownership, convergence, conflict behavior, safe deletion boundaries, and
  its relationship to authored roles, permissions, and grants.
- Define schema creation, migration ordering, clean-clone database bootstrap, test database isolation, fixtures,
  and recovery behavior for interrupted or failed migrations.
- Define an idempotent CLI administrator bootstrap that is invitation-led, auditable, non-interactive when
  explicitly configured, safe to retry, and never exposed as a public first-user route.

## Resolution boundary

This ticket may use disposable persistence prototypes against the WF-002 local topology. It may not add mappings,
migrations, repositories, tables, bootstrap commands, or seed data, and it may not reproduce package-owned Domain
or Application logic.

## Resolution

Closed. WF-001 and WF-002 are closed. The [prototype](../research/WF-004-persistence-bootstrap-prototype.md) checked a
read-only MySQL transaction boundary and ran the existing first-admin tests. It did not qualify write rollback,
concurrent fences, actual admission wiring, migrations, or live bootstrap.

**Approved database layout:** After [TASK-00010](../../tasks/archive/00010-TASK.md) and [TASK-00011](../../tasks/archive/00011-TASK.md),
configure `database/migrations/` for migration files, `database/seeds/` for explicit seed data, and `database/schema/`
for Doctrine ORM XML mappings, not SQL snapshots. Preserve existing migration class names and applied history.
Seeds must not contain credentials or replace invitation-led first-admin bootstrap. This is follow-up scope,
not a change to either TASK or execution authority.

**Approved ORM direction:** John chose Doctrine ORM for Symfony-owned account persistence, including User, Role
and Permission, with XML mappings and an `EntityManager`-backed implementation of `TransactionalUnitOfWork` that
owns flush and commit. This supersedes the DBAL-first recommendation for future implementation, not the current
slice. Keep repository ports and consume public package contracts without copying package types. Explicit DBAL
operations may still enforce locking or conditional writes where needed, but coupled writes and audit must use
the same actual connection and transaction as the EntityManager. Preserve exact-state conflict checks, reference
fences, and honest handling of an uncertain commit. The layout move alone does not authorize a repository conversion.

**Approved persistence and bootstrap baseline:** John accepted the [prototype recommendation](../research/WF-004-persistence-bootstrap-prototype.md#proposed-decision):
one account transaction for coupled writes and audit; checks against exact stored state; operator-only managed
policy; and invitation-led CLI bootstrap that resumes from verified persisted progress. Require isolated migration
rehearsal, two-connection concurrency and rollback checks, verification of admission service wiring, and bootstrap
re-entry checks after each independent commit before accepting wider implementation. No implementation is authorized here.
