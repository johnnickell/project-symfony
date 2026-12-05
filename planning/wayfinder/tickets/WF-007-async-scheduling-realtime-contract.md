# WF-007 — Async, Scheduling, and Realtime Contract

**Labels:** `wayfinder:grilling`
**Mode:** HITL
**Status:** Closed
**Gate:** Satisfied; John approved the delivery, scheduling and realtime handoff.
**Map:** [Symfony AccessControl Starter Application](../symfony-access-control-application-map.md)
**Depends on:** WF-002, WF-004, WF-005, WF-006

## Question

What reliable local contract should connect committed AccessControl work to Redis-backed workers, scheduled tasks,
asynchronous delivery, and authorized Mercure SSE updates?

## Must decide

- Define Messenger buses, Redis stream transports, routing, serialization/versioning, unique consumer names,
  concurrency, acknowledgement, retry/backoff, dead-letter or failure transport, redelivery, and operator commands.
- Define transaction-to-dispatch ordering and whether any durable handoff is required so rolled-back work is never
  delivered and failed publication remains recoverable without overstating broker guarantees.
- Define Scheduler providers, cadence and timezone authority, overlap prevention, missed-run behavior, worker
  consumption, graceful shutdown, and observable failure semantics.
- Classify mail and other external delivery as synchronous or asynchronous, with retry safety, idempotency,
  correlation, and testing seams.
- Define Mercure hub composition, versioned allowlisted event envelopes, topic naming, private updates,
  subscription authorization, reconnection, last-event handling, and authoritative refetch behavior.
- Use consistent JSON domain-event payloads on authorized private topics. Approve each event type and its full
  serialized payload explicitly; define which clients refetch and which may apply an event directly.
- Define which released package events are externally observable, internal-only, coalesced, or deliberately absent
  from realtime delivery.

## Resolution boundary

This ticket settles async, schedule, and realtime contracts for local development. It may not configure transports,
run workers, create schedules, publish events, or make production durability or availability claims.

## Resolution

Closed. John approved the scheduled credential delivery and private Mercure scope below. The approved recovery
path does not use Redis wake-ups; additional queue consumers and event types are outside this decision. Require
runtime evidence for scan overlap and restart recovery, topic admission, and closure of open subscriptions at token
expiry. This decision is not implementation authority or runtime qualification.

### Accepted ownership of pending credential delivery

Use the [existing account slice](../../../ARCHITECTURE.md#transport-and-future-integrations) and the
[released delivery contract](https://github.com/johnnickell/fight-access-control/blob/6258682512e2c8d76a3fa655dd633167bd8f55b6/docs/credential-delivery.md)
as the baseline. Invitations and password resets already record recoverable work with the account change. The
local CLI worker discovers eligible committed generations and dispatches package operations. The package claims
work before calling the provider outside the transaction and records the outcome separately. This is recoverable
work, not an exactly-once send guarantee.

**Accepted:** John approved keeping those committed records as the source of truth. The wider scheduler or Messenger
transport can wake workers, but a lost or duplicate broker message must not lose work or authorize a second
invitation. A later scheduled scan must recover eligible work without a new account command. Do not introduce a
second outbox for invitation/reset delivery. Consider a separate durable handoff only for an operation that lacks
recoverable work and actually requires durable delivery. This does not change the existing manual local lane or
settle the scheduler cadence and private Mercure behavior.

This matches the persistence and recovery boundary in [Fight Agent OS](https://github.com/johnnickell/fight-agent-os/blob/116b05fb6455a5b928904f97c7bf991b3f2e2212/docs/engineering/CREDENTIAL_RECOVERY.md).
Its current `credential:delivery` command does bounded one-shot discovery and expiry through AccessControl; the
runbook does not claim an enrolled recovery scheduler or Redis wake-up path.

### Accepted scheduling baseline

John approved a periodic scan of committed work for the wider starter, without Redis wake-ups for invitations or
password resets unless a later requirement calls for lower latency. Keep the existing bounded one-shot CLI path
for manual operation; scheduled execution uses the same recovery boundary rather than creating a second delivery
pipeline. John approved one bounded scan per minute through Symfony Scheduler, skipping ticks while a scan is
still running. After downtime, the next scan picks up eligible committed records rather than replaying missed ticks.
Skipped ticks do not discard persisted work.

### Credential delivery is not a realtime event

John's direction is to publish no Mercure signal for invitation or password-reset delivery. Use the existing
authorized status read where available; pending work, provider outcomes and credentials are not a realtime feed.

### Approved realtime scope: User, Role and Permission catalogs

John prefers private Mercure events with useful payloads for committed User, Role and Permission creation,
updates and removal, rather than paying for private subscriptions that only carry invalidation strings. Publish
only explicitly approved domain events after commit, using the serialized event from `EventMessage::payload()`
as JSON. Do not publish the outer `EventMessage` or its bus metadata. The initial UI still refetches affected
authorized data in the background; future consumers may use an approved payload directly. This does not create
new mutation endpoints or expose credential delivery.

Review each candidate's complete serialized payload and intended topic audience before allowlisting it. An event
that contains credentials, restricted audit details, or fields not readable by everyone on the topic is not eligible
as-is. The [payload audit](../research/WF-007-mercure-event-payload-audit.md) covers Permission, Role and User
candidates and screens Agent events without approving Agent publication. John chose the Common canonical event
name (`payloadType()->toString()`): the dot-separated PascalCase form of the fully qualified class name,
for example `Fight.AccessControl.Domain.AccessControl.Role.Event.CustomRoleRenamed`. A PHP class or namespace
rename that changes that name is a client contract
change. John rejected introducing additional catalog events. Only existing domain events are candidates; where a
payload exceeds the topic's read scope or no matching event exists, do not publish it under this decision.

Consider every committed change visible in the supported User, Role and Permission catalogs, including User
lifecycle state transitions, for coverage by eligible existing events. This does not extend to credential, login,
session, or delivery events, and does not introduce writers that do not exist. John approved including membership changes: User–Role changes refresh open User details,
and Role–Permission changes refresh open permissions panels. Use approved catalog-safe payloads to trigger refetch.
If a payload exposes the Role–Permission relationship itself, admit it only on a topic restricted to subscribers with
both `READ_ROLES` and `READ_PERMISSIONS`, matching the membership API. Do not publish the raw association events to
single-permission topics. Exact event types and fields still require allowlisting.

John approved separate private Users, Roles, and Permissions topics. Admit a subscription only when the current
principal has the corresponding catalog read permission. The client refetches through the protected API on
reconnect rather than assuming it received every signal. A subscription is not authority to read records;
subsequent API requests still check current authority.

John approved a private Mercure subscription token with exactly the same `exp` as the API access JWT that
carries it. There is no separate Mercure duration; access JWT lifetime is owned by WF-005. Symfony checks current
catalog permissions again when issuing a replacement on refresh. Keep the hub signing key separate from the API
signing secret. A
subscriber who loses permission may still receive approved event payloads until the token expires, but the API
continues to deny unauthorized refetches. Before enabling publication, verify that the configured hub ends
already-open subscriptions at expiry. If that limit cannot be demonstrated, keep payload publication disabled.

### Publication gap to resolve

John approved `Fight.AccessControl.Domain.AccessControl.Role.Event.CustomRoleRenamed` unchanged on the private
Roles topic for `READ_ROLES` subscribers. Its payload has `actor_id` (the actor's User ID), `role_id`, `name`,
and `renamed_at` (the timestamp). John also approved `CustomRoleCreated` (`actor_id`, `role_id`, `name`,
`created_at`) and `CustomRoleRemoved` (`actor_id`, `role_id`, `removed_at`) unchanged for the same audience,
under their canonical names.

John approved `CustomRolePermissionGranted` (`actor_id`, `role_id`, `permission_id`, `granted_at`) and
`CustomRolePermissionRevoked` (`actor_id`, `role_id`, `permission_id`, `revoked_at`) unchanged under their canonical
names on the private Role–Permission membership topic. Subscribers must hold both `READ_ROLES` and
`READ_PERMISSIONS`. These approvals do not authorize implementation.

John approved `UserDisabled` and `UserEnabled` unchanged under their canonical names on the private Users topic
for `READ_USERS` subscribers. Both contain `actor_id` and `user_id` only. John separately approved `UserRestored`
unchanged for the same audience: `actor_id`, `user_id`, `restoration_state`, and nullable `activation_delivery_id`.
The delivery ID is a record identifier, not an activation credential or proof that mail was sent. This exception
does not extend to credential delivery events, which remain excluded.

John also approved `UserInvited` unchanged under its canonical name on the private Users topic for `READ_USERS`
subscribers. It contains `actor_kind`, `actor_id`, `user_id`, `activation_delivery_id`, `email`, and `issued_at`.
This announces the creation of a pending User, not mail delivery, receipt, or activation.

John approved `PendingInvitationCorrected` (`actor_id`, `user_id`, `email`, `activation_delivery_id`) and
`UserActivated` (`user_id`, `refresh_session_id`, `activated_at`) unchanged under their canonical names for
private `READ_USERS` subscribers. This explicitly permits the session record ID in the activation event, not a
refresh credential or a general session activity feed.

John approved `RoleAssignedToUser` and `RoleRemovedFromUser` unchanged under their canonical names on a private
User–Role membership topic requiring both `READ_USERS` and `READ_ROLES`. Both contain `actor_id`, `target_user_id`,
`role_id`, and the respective `assigned_at` or `removed_at` timestamp. Assignment adds `actor_kind: system` for
system attribution. Neither event is published to a single-permission topic.

John agreed to publish no Permission-definition event at this stage. The installed release has no standalone
Permission lifecycle event. `ManagedPolicyReconciled` carries a combined Role and Permission plan and is not
allowlisted for the Permissions topic. Role–Permission changes remain covered by the approved membership events.

For other events, use a narrower authorized audience if its members may see every field; otherwise leave the
event unpublished and use ordinary authorized reads. Do not invent event types, truncate a payload under its
canonical name, or assume that all committed catalog changes will have realtime coverage. Explicitly approve
each supported event and audience pair before publication.
