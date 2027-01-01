---
id: TICKET-00021
epic: EPIC-00005
title: Align the Symfony starter adapters with Fight conventions
status: done
approved: yes
blocked_by:
---

# Align the Symfony starter adapters with Fight conventions

## Outcome

Make the template's existing workspace and account adapters easier to find and reuse without changing account behavior. This maintainer-requested follow-up to [EPIC-00005](../../epics/archive/00005-EPIC.md) applies the [Symfony engineering standards](../../../docs/engineering/STANDARDS.md) and addresses the adapter gaps identified by [TASK-00028](../../tasks/archive/00028-TASK.md).

## Use cases and contracts

- A browser opening an eligible deep link receives the same React shell as `/`. API, MCP, diagnostics and asset requests keep their own routing and failures. Serving the shell grants no account access and issues no command or event.
- A maintainer finds HTTP entry and response classes by transport, Console and Mail by responsibility, and account repositories under Persistence. Symfony owns route discovery, composition and enforcement. The existing package commands, queries, events and authority checks keep their contracts.
- An account operation uses Doctrine ORM for ordinary mapped persistence. Where exact SQL is necessary, preserve the documented [WF-004 guarantees](../../wayfinder/tickets/WF-004-doctrine-persistence-bootstrap-contract.md#resolution), including coupled audit and write behavior. No new schema or data is required.

## Scope and exclusions

Align the owned adapter layout, route and HTTP metadata, shell rendering, and repository implementation. Give each HTTP operation an Action and Responder in its feature. Use Symfony's enforced permission declarations for the private OpenAPI 3.1 export and validate explicit input sources without changing admission order. Put ORM queries and locks in concrete repositories and map package-owned grant aggregates without duplicate storage entities or new identity or ordering fields. Keep live authorization and exact, atomic grant replacement. Do not add APIs, MCP or Agent access, change package contracts, redesign first-admin or mail delivery, or broaden environment availability. In-document React navigation remains [TASK-00025](https://github.com/johnnickell/project-symfony/blob/fe3f490b8bbd93d336946ed1bc56bd481838544d/planning/tasks/00025-TASK.md).

## Acceptance criteria

- [ ] Existing adapter entry points and bindings use the new layout and naming. The Symfony route collection, private OpenAPI export, actual HTTP behavior and CLI entry points agree with the retained contracts.
- [ ] Direct browser deep links receive the shell without capturing reserved paths or wrong-method requests. The development profiler retains its current collection boundary.
- [ ] Ordinary persistence uses Doctrine ORM. Any remaining DBAL exception names the guarantee it protects. Preserve existing data, write fences, conflicts and rollback.
- [ ] Active sessions and the User, Role and Permission catalogs keep the same filters, bounded page sizes, stable ordering and totals on empty and out-of-range pages. Page and count may come from separate ORM queries; they need not share a snapshot during concurrent writes.

## Dependencies and verification

Build on the completed [ORM cutover](../../tasks/archive/00016-TASK.md) and [Symfony security work](00018-TICKET.md), not a second cutover. The TASK supplies focused routing, contract and persistence evidence alongside the existing build, independent Review and applicable QA.

## Implementation TASKs

<!-- planning:children -->
| Order | Record | Parent | Status | Blockers / gates | PR |
| --- | --- | --- | --- | --- | --- |
| 1 | [TASK-00029 — Refactor Symfony HTTP, console, mail and persistence adapters](../../tasks/archive/00029-TASK.md) | [TICKET-00021 — Align the Symfony starter adapters with Fight conventions](00021-TICKET.md) | done | — | https://github.com/johnnickell/project-symfony/pull/66 |
<!-- /planning:children -->
