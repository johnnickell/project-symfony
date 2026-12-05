# WF-008 — Complete HTTP Operation Matrix

**Labels:** `wayfinder:grilling`
**Mode:** HITL
**Status:** Closed
**Gate:** Satisfied; John approved the HTTP matrix and non-HTTP exclusions.
**Map:** [Symfony AccessControl Starter Application](../symfony-access-control-application-map.md)
**Depends on:** WF-003, WF-005, WF-006, WF-007

## Question

What exact HTTP surface exposes every consumer-relevant released AccessControl workflow while keeping CLI,
worker, and composition-only capabilities deliberately outside HTTP?

## Must decide

- Enumerate authentication, invitation, activation, account, credential, user, role, permission, grant, session,
  managed-policy, and machine-agent operations from the WF-001 classification.
- For every operation, define method and path, API version, request inputs, response output and envelope, success
  and error status codes, authentication and permission, audit outcome, and information-disclosure boundary.
- Define idempotency and concurrency contracts, conditional updates, pagination, filtering, sorting, stable cursors,
  limits, rate/throttle behavior, and asynchronous acceptance where applicable.
- Mark each package capability accounted for as HTTP, CLI, worker, composition-only, or unsupported, with a reason
  and owning ticket for every non-HTTP exclusion.
- Map human operations to SPA journeys while preserving documented API or CLI access for machine and operator
  capabilities that have no required UI.
- Define operation IDs and schema ownership so the OpenAPI artifact is complete and mechanically reviewable.
- Map every row to its Fight Common CQRS dispatch, package command/query or synchronous security service, Action,
  Responder, transaction owner, audit effect, and post-commit delivery/realtime effects.
- Record denied, unauthenticated, invalid, missing, conflicting, expired, revoked, replayed, throttled, and concurrent
  outcomes wherever each can occur; absence from the canonical document must be explicit rather than accidental.

## Required evidence

- A bidirectional inventory covers every externally relevant released command, query, and synchronous service once,
  including invitation delivery/retry/status, email change, password reset, session revocation, managed policy, User,
  Role, Permission, and Agent administration.
- Every client-consumed operation has one stable path/method/operation ID, request and response schema, security
  requirement, success/error status set, Action/Responder pair, CQRS target, audit outcome, and concurrency rule.

## Resolution boundary

This ticket may settle the complete interface matrix. It may not implement routes or schemas, add UI screens, or
expose package internals merely to claim completeness.

## Resolution

Closed. John approved the [HTTP matrix](../research/WF-008-http-operation-matrix.md) for all 36 declared account
operations and its non-HTTP exclusions. Keep the existing account endpoints, with Mercure token issuance and
transport as specified below. Runtime verification of the firewall, operations and Mercure stream remains
implementation work; closure grants no implementation authority.

### Accepted subscription token issuance

Use the existing [Symfony routes](../../../config/routes.php) and [OpenAPI wire descriptions](../../../scripts/account-openapi-contract.php)
for the current account API. Preserve the accepted packed client's operations rather than re-deciding methods or
response shapes already covered by [WF-010's scoped contract](WF-010-implementation-handoff-acceptance-contract.md#api-and-admission).
Reconcile the final matrix with those sources and the approved WF-005 firewall; this is not proof of live routing.

John chose to include the separately signed Mercure subscriber JWT in the new API access JWT's `rtt` (realtime
 token) claim at issuance and refresh, with the same `exp`. Derive allowed topics from current permissions and
 the server's allowlist. Do not issue subscription authority when no topic is allowed. Do not add a token endpoint,
 top-level response field, or credential to `/me`. The hub stream stays separate from the account API.

John approved trying a fetch-based SSE client over the same origin. The browser reads `rtt` in memory and sends
only that token to the hub as `Authorization: Bearer <rtt>`, never the outer API JWT or a token in a URL. Replace
the stream on successful access JWT refresh to use the new token; stop listening on sign-out or when there is no
valid `rtt`. Refetch authorized data on reconnect. The [WF-007 expiry gate](WF-007-async-scheduling-realtime-contract.md#approved-realtime-scope-user-role-and-permission-catalogs)
still applies. This is a planning choice, not implementation authority or proof that the stream works.
