---
id: TICKET-00016
epic: EPIC-00005
title: Prepare the isolated local runtime and database layout
status: done
approved: yes
blocked_by: TICKET-00015
---

# Prepare the isolated local runtime and database layout

## Outcome

A developer can run the [Symfony project template](../../epics/archive/00005-EPIC.md) locally with checkout-owned HTTPS and storage, and migrate the named account database without breaking existing migration history. Apply [WF-002](../../wayfinder/tickets/WF-002-local-development-runtime-contract.md) and the [WF-004 layout decision](../../wayfinder/tickets/WF-004-doctrine-persistence-bootstrap-contract.md#resolution).

## Use cases and contracts

- Prepare from locked dependencies using the repository wrappers. Explicit local migration targets the selected checkout; it does not run on HTTP boot. Report unavailable required services with a useful explanation and do not reset data or keys.
- Two checkouts can run concurrently with distinct origins, ports and storage. Ordinary shutdown preserves state. Keep the hub and databases internal; configure Redis privately for optional cache use, never as account authority.
- Existing migrations move to `database/migrations/` with their class names and applied history intact; configure `database/schema/` for Doctrine ORM XML and `database/seeds/` for explicit seed data. No administrator identity or credentials in seeds.
- This requirement changes local tooling and storage ownership, not account API commands, queries, permissions or published events. Operator actions apply only to the selected checkout.

## Scope and exclusions

Reuse the Flex and frontend layout work without changing it. Provide runtime configuration and setup, migration, health and cleanup documentation. ORM repository conversion, scheduler and realtime behavior belong to separate requirements. No production rollout, public diagnostics or automatic data deletion.

## Acceptance criteria

- [ ] New and already-migrated isolated databases recognize the same migration identities. The layout change does not reapply historical migrations or lose data. Failed or interrupted migrations have a documented inspect-and-recover path.
- [ ] Qualify required services and isolated origins, ports, data and storage with two simultaneous checkouts; verify refusal of mismatched ownership or occupied ports and data-preserving shutdown.
- [ ] Redis is available privately for consumers that opt in. No default change for all cache pools or Redis wake-up path for credential delivery.

## Dependencies and verification

[TICKET-00015](00015-TICKET.md) owns TASK-00010 and TASK-00011. The database layout follows both; do not absorb their scope. Use repository wrappers and focused runtime checks rather than product tests of the wrappers. The EPIC owns the single assembled clean-clone walkthrough.

## Implementation TASKs

<!-- planning:children -->
| Order | Record | Parent | Status | Blockers / gates | PR |
| --- | --- | --- | --- | --- | --- |
| 14 | [TASK-00014 — Move the database layout without replaying migrations](../../tasks/archive/00014-TASK.md) | [TICKET-00016 — Prepare the isolated local runtime and database layout](00016-TICKET.md) | done | — | https://github.com/johnnickell/project-symfony/pull/54 |
| 15 | [TASK-00015 — Start two isolated HTTPS checkouts with private services](../../tasks/archive/00015-TASK.md) | [TICKET-00016 — Prepare the isolated local runtime and database layout](00016-TICKET.md) | done | — | https://github.com/johnnickell/project-symfony/pull/57 |
<!-- /planning:children -->

## Progress and closeout

John approved the complete two-TASK split: [TASK-00014](../../tasks/archive/00014-TASK.md) for the database layout and
[TASK-00015](../../tasks/archive/00015-TASK.md) for the isolated HTTPS runtime. Prefer the layout first without making it a
blocker for the runtime. The TASK records own their execution authorization and checkout selection.
