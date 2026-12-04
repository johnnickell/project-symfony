# WF-003 — ADR HTTP and OpenAPI Contract

**Labels:** `wayfinder:prototype`
**Mode:** HITL
**Status:** Closed
**Gate:** Satisfied; John approved the HTTP and OpenAPI proposal.
**Map:** [Symfony AccessControl Starter Application](../symfony-access-control-application-map.md)
**Depends on:** WF-001

## Question

Which Symfony-native request/response composition proves a consistent ADR API while preserving the released
package contracts and making OpenAPI documentation authoritative?

## Must decide

- Prototype Action `handle()` services, Domain/application delegation, and Responder `respond()` ownership without creating a
  Fight bundle or moving framework types across the adapter boundary.
- Define request DTO construction, validation, normalization, unknown-field handling, content negotiation, and
  stable response-envelope rules.
- Define API versioning, route naming, status-code semantics, exception-to-problem mapping, correlation metadata,
  and safe error disclosure.
- Select the OpenAPI authority and generation/verification workflow so documented operations and schemas cannot
  silently drift from executable HTTP behavior.
- Generate exactly one OpenAPI 3.1 document in one pass from the installed Fight AccessControl
  `openapi/` schema carriers via `openapi/bootstrap.php` plus Symfony-owned Actions, request/response DTOs, routes,
  security declarations, and project components; never generate and merge separate specs. The
  [v0.4.0 audit](../research/WF-001-v0.4.0-contract-delta-research.md) corrects the earlier `resources/openapi/`
  path assumption and records schema findings that must be resolved under WF-001 before this decision proceeds.
- Make Symfony authoritative for canonical paths, methods, operation IDs, payload and safe-error semantics,
  authentication behavior, and client-consumed realtime event shapes while leaving servers and generated ordering
  free to vary in downstream starters.
- Keep the generator, servers, tags, operations, security schemes, status codes, framework errors, and drift
  checks Symfony-owned. Decide whether any consumer requires a checked-in snapshot or Swagger UI.
- Establish how authentication, authorization, pagination, idempotency, and asynchronous acceptance are expressed
  consistently before enumerating operations in WF-008.

## Resolution boundary

This ticket may use disposable prototypes to settle HTTP architecture and documentation authority. It may not
implement production endpoints, choose persistence details, or claim that an operation exists before WF-001 finds
its released package contract and WF-008 assigns its complete interface.

## Resolution

Closed. The WF-001 dependency is satisfied by the [accepted release and boundary decision](WF-001-released-package-contract-audit.md#resolution).
The [disposable prototype](../research/WF-003-http-contract-prototype.md) matched selected form-metadata responses
with the generated document through the Action, Responders and web wrapper. A separate CLI Kernel attempt did not
resolve the controller; the response comparison used a dispatch shim and does not establish deployed routing.

**Accepted:** John approved the [prototype proposal](../research/WF-003-http-contract-prototype.md#proposed-decision).
Symfony owns route and wire metadata and generates one private OpenAPI 3.1 document using the installed Fight
AccessControl schema carriers directly. Use the existing `scripts/account-openapi.php` exporter; an optional local
copy belongs under ignored `var/reports/`. Do not check in a generated snapshot or add Swagger UI without a named
consumer requirement. Require focused checks of actual responses at the configured web entrypoint for later
implementation. That entrypoint remains unverified by this prototype. This decision does not change the existing
client contract, approve wider endpoints, or establish runtime acceptance.
