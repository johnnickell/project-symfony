---
id: TICKET-00022
epic: EPIC-00005
title: Make Symfony HTTP contracts explicit without changing the wire
status: ready-for-agent
approved: yes
blocked_by:
---

# Make Symfony HTTP contracts explicit without changing the wire

## Outcome

Follow up on [TASK-00029](../tasks/00029-TASK.md) under [EPIC-00005](../epics/00005-EPIC.md). Use its delivered wire behavior as the baseline. Make an operation's input, permission and response contract visible at its Action and Responder, and use one Web Action for the React shell.

## Use cases and contracts

- A form and its backend use the same declared rules. A stable form name lets the existing approved metadata surface or a future frontend JSON exporter identify public rules; declaration alone does not publish them. A list operation declares and enforces query rules without a form name.
- Symfony authorizes a protected Action once at entry for the same principal and permission. The Action uses that principal and the existing package command or query. Target decisions and required fresh checks inside writes still apply.
- API clients receive the same status, envelope, safe errors, headers and cookies. A browser deep link receives the same shell; reserved paths and failures are not masked. The shell and form metadata reads add no business commands or events.

## Scope and exclusions

Align owned HTTP Actions, Responders, input handling, routes and local Symfony compiler passes. Keep the existing private OpenAPI 3.1 contract and public form allowlist. No new endpoint, frontend generator or React navigation change, package upgrade, persistence or schema change, release or deployment. [TASK-00025](../tasks/00025-TASK.md) remains the owner of in-document navigation.

## Acceptance criteria

- [ ] Input declarations enforce the existing raw input, validation and admission behavior; public form metadata exposes only approved rules.
- [ ] One entry permission check, direct and readable Action dependencies, semantic JSend responses, and the single shell route preserve observable API and HTTPS behavior.
- [ ] Named compiler passes keep existing registration and diagnostic scope; checks confirm no wire or environment drift.

## Dependencies and verification

[WF-003](../wayfinder/tickets/WF-003-adr-http-openapi-contract.md#resolution) and [WF-006](../wayfinder/tickets/WF-006-principal-authorization-mapping.md#accepted-http-permission-declaration) retain authority for wire and permission behavior. The TASK supplies focused before/after evidence and the normal gate; publication and merge remain separate.

## Implementation TASKs

<!-- planning:children -->
| Order | Record | Parent | Status | Blockers / gates | PR |
| --- | --- | --- | --- | --- | --- |
| 14 | [TASK-00030 — Complete the Symfony HTTP adapter conventions](../tasks/00030-TASK.md) | [TICKET-00022 — Make Symfony HTTP contracts explicit without changing the wire](00022-TICKET.md) | ready-for-agent | —; execution authorization missing | — |
<!-- /planning:children -->

## Progress and closeout

[TASK-00030](../tasks/00030-TASK.md) records the requested top-priority revision. No execution authorization is recorded here.
