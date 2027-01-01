# Symfony AccessControl Starter Application

**Label:** `wayfinder:map`
**Status:** Active

> This map is an **index, not a store**. Each material decision lives in exactly one linked ticket under
> `tickets/`; this map only summarizes the linked resolutions and shows the next decision frontier.

## Destination

Chart the AccessControl foundation for a Symfony project template that downstream teams can configure and deploy to their own environments. The template consumes released Fight package contracts.
The installed AccessControl v0.11.0 / Common v1.5.1 pair is the approved audit target; v0.8.0 / v1.4.0 is a
historical installation baseline. AccessControl v0.4.0 remains the last full audit baseline. WF-001 closed after the
released contract comparison and approval of the operator CLI and protected worker baseline.
The separately accepted TASK-00009 account slice is not gated on that closure. The planned
application composes MySQL, Redis, Nginx, PHP-FPM, PHP-CLI workers, Cron scheduling, private Mercure SSE, every
consumer-relevant AccessControl workflow, OpenAPI documentation, and an editable React SPA under `client/`
compiled into `public/dist/`.

The starter owns Symfony composition and every framework, persistence, HTTP, security, and presentation adapter.
It consumes the packages through their public Composer contracts only; it does not copy package Domain or
Application source or introduce a Fight bundle.

**Done** = every linked decision ticket is closed, the operation matrix accounts for every consumer-relevant
released AccessControl capability or explicitly excludes it as non-HTTP, all remaining fog is resolved or
excluded, and the map links to its resulting accepted EPIC, requirement TICKETs, and approved TASK handoff under
the verified [local lifecycle](../CONVENTIONS.md). Existing legacy PRD/ticket references retain their authority;
this routing clarification changes no WF decision or implementation gate.

## Notes

- This is a decision-only map. It introduces no application API, database schema, environment variable, package
  dependency, runtime behavior, or release claim.
- The repository's Compose setup is for local development and acceptance. Downstream teams choose their deployment topology and environment configuration.
- Initial administration is invitation-led, with an idempotent CLI bootstrap and no public first-user or
  self-registration backdoor.
- Mercure is the selected realtime transport for the broader starter. Its editable-source plan remains outside
  the [approved packed-frontend slice](tickets/WF-009-react-spa-architecture-journeys.md#approved-frontend-delivery-for-task-00598).
- Fight AccessControl v0.4.0 ships scan-only reusable schemas under `openapi/`, loaded through
  `openapi/bootstrap.php`; the earlier `resources/openapi/` assumption is superseded by release evidence.
  Symfony owns canonical paths, methods, operation IDs, wire semantics, authentication behavior, the realtime
  event contract, and the complete document. The catalog mismatch recorded in WF-001 has released regression
  evidence at v0.11.0.
- Symfony generates one OpenAPI 3.1 document in one pass by scanning the installed package schema resources and its
  own Actions, DTOs, routes, security declarations, and project-specific components. It never merges two specs.
- The wider frontend uses the shared React package with an editable Symfony host shell. WF-009 supersedes the
  original source-copy plan; use the existing typed client and the private OpenAPI contract.
- Machine and operator capabilities must remain fully usable through the documented API or CLI without mandatory
  UI coverage.
- Private reference lessons may be translated into generic requirements, but private identities, paths, hashes,
  internals, and derivation claims must not enter public artifacts.
- Current Symfony documentation makes the proposed composition feasible: controller services with `handle()`
  support the selected ADR shape; Responders use `respond()`; Scheduler schedules are consumed by Messenger workers; Redis Messenger transport uses
  streams and requires unique consumer names; and Mercure provides an SSE hub. See
  [controller services](https://symfony.com/doc/7.4/controller/service.html),
  [Scheduler](https://symfony.com/doc/current/scheduler.html),
  [Messenger](https://symfony.com/doc/current/messenger.html), and
  [Mercure](https://symfony.com/doc/current/mercure.html).
- WF-001 preserves [v0.1.0 baseline evidence](research/WF-001-released-package-contract-audit-research.md) and now
  records the [v0.4.0 released-contract audit](research/WF-001-v0.4.0-contract-delta-research.md). John replaced the
  earlier v0.2.0 target with v0.4.0. Release availability and declared Common compatibility are verified, but the
  invitation-status schema contradicted the v0.4.0 view and its delivery catalog coverage had gaps. John's earlier
  v0.5.0 correction plan is historical. The [v0.11.0 boundary audit](research/WF-001-v0.11.0-boundary-audit.md)
  links exact-tag regression evidence, confirms the registered operation delta and verifies the dev account export.
  [WF-001](tickets/WF-001-released-package-contract-audit.md#upstream-resolution-plan-and-resume-condition) owns
  the resume conditions. Do not create duplicate upstream work.

## Decisions so far

1. **[Released Package Contract Audit](tickets/WF-001-released-package-contract-audit.md) is closed.** The v0.4.0
   audit establishes release identity, published installable metadata, declared Common compatibility, schema
   resources, and the baseline public-contract delta. For v0.11.0, released schema regressions and the dev slice
   export are recorded. John accepted operator CLI for Agent, Feature and managed policy, with protected workers
   for delivery and maintenance. See the [accepted boundary](tickets/WF-001-released-package-contract-audit.md#resolution).
2. **[Local Development Runtime Contract](tickets/WF-002-local-development-runtime-contract.md) is closed.**
   Accepted isolated HTTPS origins, service topology and image policy, explicit readiness, and data-preserving
   shutdown. Runtime implementation and qualification remain later work.
3. **[ADR HTTP and OpenAPI Contract](tickets/WF-003-adr-http-openapi-contract.md) is closed.** John approved one private
   Symfony OpenAPI export using installed package schemas, preserving the existing client contract and requiring
   focused response checks at the actual web entrypoint during later implementation.
4. **[Doctrine Persistence and Bootstrap Contract](tickets/WF-004-doctrine-persistence-bootstrap-contract.md) is
   closed.** John accepted Symfony-owned Doctrine ORM with XML mappings and an EntityManager-backed transaction,
   coupled state and audit commits, operator-only policy, and restartable invitation-led bootstrap. The database layout is follow-up after TASK-00010 and TASK-00011.
5. **[Authentication and Account Security Contract](tickets/WF-005-authentication-account-security-contract.md) is
   closed.** John accepted the stateless Symfony `/api` firewall, JWT by default, explicit exceptions keeping
   existing route checks, and the current account lifecycle. Runtime verification remains implementation work.
6. **[Principal and Authorization Mapping](tickets/WF-006-principal-authorization-mapping.md) is closed.** HTTP Actions declare
   exact permissions with `IsGranted`; future MCP entry points check independently. Project-specific ownership
   checks belong at adapter entry where possible, with no blanket transaction-time permission recheck.
7. **[Async, Scheduling, and Realtime Contract](tickets/WF-007-async-scheduling-realtime-contract.md) is closed.** Run one
   bounded credential scan per minute and recover from persisted work. Publish only approved existing events on
   private Mercure topics only after verifying that subscriptions end at token expiry, which matches the API JWT expiry.
8. **[Complete HTTP Operation Matrix](tickets/WF-008-complete-http-operation-matrix.md) is closed.** John approved the
   existing 36 account operations and deliberate non-HTTP exclusions. Mercure adds no account endpoint.
9. **[React SPA Architecture and Journeys](tickets/WF-009-react-spa-architecture-journeys.md) is closed.** John approved
   the existing shared React package and editable Symfony shell without another prototype. The Mercure stream
   remains future client integration work.
10. **[Implementation Handoff Acceptance Contract](tickets/WF-010-implementation-handoff-acceptance-contract.md) is
    closed.** John approved the implementation sequence, normal gates, focused risk checks and one assembled
    clean-clone walkthrough. [EPIC-00005](../epics/archive/00005-EPIC.md) records the destination and completed decomposition.

## Tickets

| Ticket | Type | Mode | Status | Depends On | Gate |
|---|---|---|---|---|---|
| [WF-001 — Released Package Contract Audit](tickets/WF-001-released-package-contract-audit.md) | Research | AFK | **Closed** | — | Wider boundary approved |
| [WF-002 — Local Development Runtime Contract](tickets/WF-002-local-development-runtime-contract.md) | Grilling | HITL | **Closed** | — | — |
| [WF-003 — ADR HTTP and OpenAPI Contract](tickets/WF-003-adr-http-openapi-contract.md) | Prototype | HITL | **Closed** | WF-001 | HTTP and OpenAPI proposal approved |
| [WF-004 — Doctrine Persistence and Bootstrap Contract](tickets/WF-004-doctrine-persistence-bootstrap-contract.md) | Prototype | HITL | **Closed** | WF-001, WF-002 | Persistence, bootstrap and layout approved |
| [WF-005 — Authentication and Account Security Contract](tickets/WF-005-authentication-account-security-contract.md) | Grilling | HITL | **Closed** | WF-003, WF-004 | Firewall handoff approved |
| [WF-006 — Principal and Authorization Mapping](tickets/WF-006-principal-authorization-mapping.md) | Grilling | HITL | **Closed** | WF-001, WF-004, WF-005 | Adapter authorization approved |
| [WF-007 — Async, Scheduling, and Realtime Contract](tickets/WF-007-async-scheduling-realtime-contract.md) | Grilling | HITL | **Closed** | WF-002, WF-004, WF-005, WF-006 | Scheduling and realtime handoff approved |
| [WF-008 — Complete HTTP Operation Matrix](tickets/WF-008-complete-http-operation-matrix.md) | Grilling | HITL | **Closed** | WF-003, WF-005, WF-006, WF-007 | HTTP matrix and exclusions approved |
| [WF-009 — React SPA Architecture and Journeys](tickets/WF-009-react-spa-architecture-journeys.md) | Frontend baseline | HITL | **Closed** | WF-005, WF-008 | Existing package and host shell approved |
| [WF-010 — Implementation Handoff Acceptance Contract](tickets/WF-010-implementation-handoff-acceptance-contract.md) | Grilling | HITL | **Closed** | WF-002 through WF-009 | Handoff approved |

## Blocking relationships

```text
accepted contract baseline → WF-001 ──┬──→ WF-003 ──┐
                                   ├──→ WF-004 ──┼──→ WF-005 ──→ WF-006 ──┐
WF-002 ────────────────────────────┘      │      │                        │
  └───────────────────────────────────────────────────────────────────────┤
WF-004 + WF-005 + WF-006 ─────────────────→ WF-007 ───────────────────────┤
                                                                          └──→ WF-008 ──→ WF-009
WF-002 through WF-009 ───────────────────────────────────────────────────────────────────→ WF-010
WF-010 ──→ accepted EPIC, requirement TICKETs, and approved TASK handoff after lifecycle cutover
```

WF-001 through WF-010 are closed. The map remains Active pending the approved planning handoff below.

## Frontier

No open decision remains. Continue through the approved EPIC handoff, not another Wayfinder decision.

## Implementation handoff

**Approved destination: Complete AccessControl for the Symfony project template.** Use the
[WF-010 handoff](tickets/WF-010-implementation-handoff-acceptance-contract.md#resolution) for scope, sequencing,
exclusions, and acceptance evidence. The delivered account slice stays intact. This handoff calls for local verification, not carrying out a deployment or release.
[EPIC-00005](../epics/archive/00005-EPIC.md) records the approved destination and complete five-TICKET requirement split.
All five TICKETs have approved TASK plans. Decomposition is complete; this handoff does not authorize
implementation. Execution selection belongs to the [Board](../tasks/BOARD.md).

**Next:** `/skill:next`.

## Not yet specified (fog)

- Symfony's wider Agent provisioning, storage, worker and authorization design remains unspecified. Use the
  released WF-001 contracts and approved boundary without inferring a machine endpoint, UI, or runtime proof.
- WF-004 through WF-008 must consume the audited recoverable delivery, supported TransactionalUnitOfWork,
  non-null Permission tiers, shared reference/tier fences, and consumer-owned entry-point authorization changes.
  These released requirements do not settle the database, worker, security, or HTTP decisions.
- Runtime topology, image selection/pinning policy, host ports, health thresholds, volume policy, and worktree
  naming are settled in WF-002. Image manifests and running-runtime proof belong to implementation acceptance.
- Exact endpoint paths, schemas, permission names, pagination defaults, idempotency keys, rate limits, and OpenAPI
  one-pass generation inputs and normalized contract comparison remain downstream decisions.
- Exact persistence tables, indexes, lock strategies, transaction boundaries, migration sequence, and managed
  policy ownership remain downstream decisions.
- Exact browser session, JWT claim, asymmetric key, refresh reuse, CSRF/origin, email delivery, queue retry,
  scheduled cadence, Mercure topic, and subscription rules remain downstream decisions.
- Exact React libraries, page inventory, accessibility target, asset budgets, development-server behavior, and
  human UAT scripts remain downstream decisions.

## Out of scope

- Runtime or application implementation while this map is being charted.
- Copying or modifying Fight Common or Fight AccessControl source, publishing either package, or substituting an
  unreleased package revision for a required release tag.
- Production deployment topology, infrastructure-as-code, availability claims, release, publication, or public
  readiness certification.
- Public self-registration, a first-user HTTP backdoor, or unauthenticated administrator creation.
- A mandatory UI for machine-agent or operator-only capabilities.
- Copying the frontend source as a baseline or reusing Symfony backend code in downstream starters. Use the
  approved shared frontend package and host-specific framework integration.
- Archiving this map or creating broader implementation records before the decision set and handoff are complete.
  The approved [TASK-00009](../tasks/archive/00009-TASK.md) handoff is an exception for the narrower TASK-00598 slice.
  Full WF-001 closure does not gate that slice; its approval changes no other Wayfinder dependency.
