# WF-006 — Principal and Authorization Mapping

**Labels:** `wayfinder:grilling`
**Mode:** HITL
**Status:** Closed
**Gate:** Satisfied; John approved the principal and adapter authorization handoff.
**Map:** [Symfony AccessControl Starter Application](../symfony-access-control-application-map.md)
**Depends on:** WF-001, WF-004, WF-005

## Question

How do released User, Role, Permission, Session, Policy, and Agent authorization capabilities map to authenticated
human and machine principals in Symfony?

## Must decide

- Define distinct authenticated User and Agent principal shapes, credentials, token purposes, lifecycle states,
  session relationships, and denial behavior.
- Map roles, permissions, direct and inherited grants, managed policy, resource context, and package authorization
  decisions to Symfony voters or authorization services without duplicating policy logic.
- Define administrator, self-service, support/operator, and machine-agent authority boundaries, including who may
  create, inspect, modify, revoke, or impersonate each principal type.
- Define tenant or scope context if exposed by the released contracts, default-deny behavior, cache invalidation,
  revocation visibility, and audit requirements.
- Define route-level versus application-operation enforcement so controllers cannot become the sole security
  boundary and workers cannot bypass authorization rules.

## Resolution boundary

This ticket may settle principal translation and authorization composition. It may not invent package permissions,
implement voters or endpoints, require UI for machine/operator workflows, or reopen the authentication mechanics
owned by WF-005.

## Resolution

Closed. John approved the permission declarations and adapter boundaries below. Preserve the accepted `/api`
firewall and future `/mcp` separation; this does not authorize Agent routes. User and Agent identity stay distinct.
Use current AccessControl permissions and deny by default; introduce no tenant, impersonation, or shared permission
cache without a separate requirement. Exact route and operation permissions remain with WF-008.

### Accepted HTTP permission declaration

Carry forward the accepted human account checks rather than redesigning their permissions. The current slice uses
[ProtectedAccountAccess](../../../src/Adapter/Http/Security/Account/ProtectedAccountAccess.php) for exact permissions and
[GuardedAccountCommit](../../../src/Adapter/Persistence/Account/GuardedAccountCommit.php) for checks that must hold
inside the write transaction. The proposed change is how the new firewall's authenticated identity reaches those checks.

John approved thin Symfony voters and declarations such as `#[IsGranted('PERMISSION_TO:VIEW_DASHBOARD')]`.
The voter abstains from unrelated attributes. For the exact `PERMISSION_TO:` prefix, parse the remaining text as
an AccessControl `PermissionName` and check exact membership on the current authenticated principal. A malformed
permission declaration must fail closed and be diagnosable as a configuration fault; missing authority never grants
access. `VIEW_DASHBOARD` is an example, not a new permission or endpoint. Use the package's public principal
contracts: human permissions come from current Roles; future Agent permissions are direct and use their own
authentication boundary. No Agent access to the human `/api` firewall or new `/mcp` endpoint is approved.

Use package-backed permission facts, not Symfony role strings or JWT claims. The HTTP Action declares its
permission check using `IsGranted`; a future MCP entry point enforces its own permission check. Neither assumes the
other ran. CLI and workers use their own admitted authority, not a browser principal. This does not require the
optional AccessControl request subscriber or settle the route matrix.

### Accepted adapter authorization boundary

John chose adapter-first authorization, before dispatch through the CommandBus. `PERMISSION_TO:` answers only
whether the authenticated principal has the named action permission. Ownership checks are project-specific; the
starter adds them only where its own contract requires them, preferably in the HTTP Action or MCP adapter before
dispatch. A CommandHandler may check ownership if the operation needs it. There is no blanket requirement to repeat
adapter permission checks inside a transaction.

Preserve package-owned invariants, operation-specific ownership requirements, and the persistence and concurrency
checks accepted in WF-004. The existing account slice has some transaction-time checks; this decision does not remove
those or weaken its accepted behavior. Any change to that slice requires separately scoped work.
