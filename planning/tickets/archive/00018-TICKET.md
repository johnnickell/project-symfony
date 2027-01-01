---
id: TICKET-00018
epic: EPIC-00005
title: Preserve the account API behind Symfony Security
status: done
approved: yes
blocked_by:
---

# Preserve the account API behind Symfony Security

## Outcome

Place the existing account API behind the Symfony firewall without breaking its packed client or changing the [36 approved operations](../../wayfinder/research/WF-008-http-operation-matrix.md). Follow [WF-005](../../wayfinder/tickets/WF-005-authentication-account-security-contract.md#resolution), [WF-006](../../wayfinder/tickets/WF-006-principal-authorization-mapping.md#resolution) and [WF-003](../../wayfinder/tickets/WF-003-adr-http-openapi-contract.md#resolution).

## Use cases and contracts

- One stateless `/api` firewall authenticates bearer JWTs and exposes the current human identity through Symfony Security. Check live User and session on every protected request. Use the approved server-only signing profile and key rotation, not JWT roles or permissions.
- Explicit no-bearer exceptions stay on that firewall and retain their own checks. Refresh uses its cookie and CSRF proof; a successful rotation replaces the cookie, a bounded conflict changes none, and terminal replay requires sign-in again. Keep exact origin and proxy trust defaults.
- Actions declare exact permissions using `IsGranted`; preserve project-specific target checks and package invariants. Commands, queries, synchronous services, audit, safe response shapes and existing concurrency outcomes remain with the approved matrix.

## Scope and exclusions

Keep paths, operation IDs, request and response shapes, and the private OpenAPI export. No new account or Agent routes, new UI, Swagger UI, or generated copy in Git. The optional `rtt` claim and hub/client behavior belong to [TICKET-00020](00020-TICKET.md), not a requirement that this entire firewall migration precede Mercure work.

## Acceptance criteria

- [ ] At the actual configured HTTPS web entrypoint, verify protected and no-bearer routes, live authority, denied targets, safe errors, cookie rotation and conflict behavior against the packed client contract.
- [ ] Generate the private document in one pass with the installed package schema carriers. Check representative real status, headers, body and security requirements against it. Check route and operation identity without treating the document as runtime evidence.

## Dependencies and verification

Use the existing account API and a checkout-owned HTTPS environment. The ORM transition does not create a new API contract; account-compatible boundaries can be verified separately. Reuse qualifying unchanged evidence and run the same checks against assembled behavior as appropriate.

## Implementation TASKs

<!-- planning:children -->
| Order | Record | Parent | Status | Blockers / gates | PR |
| --- | --- | --- | --- | --- | --- |
| 18 | [TASK-00018 — Move the existing account API to Symfony Security without changing its contract](../../tasks/archive/00018-TASK.md) | [TICKET-00018 — Preserve the account API behind Symfony Security](00018-TICKET.md) | done | — | https://github.com/johnnickell/project-symfony/pull/59 |
<!-- /planning:children -->

## Progress and closeout

John approved the complete one-TASK plan. Build authorized implementation in the isolated checkout recorded in
[TASK-00018](../../tasks/archive/00018-TASK.md#coordination).
