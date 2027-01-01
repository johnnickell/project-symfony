# WF-010 — Implementation Handoff Acceptance Contract

**Labels:** `wayfinder:grilling`
**Mode:** HITL
**Status:** Closed
**Gate:** Satisfied; John approved the broader handoff scope, order and acceptance evidence.
**Map:** [Symfony AccessControl Starter Application](../symfony-access-control-application-map.md)
**Depends on:** WF-002, WF-003, WF-004, WF-005, WF-006, WF-007, WF-008, WF-009

## Question

What evidence must the eventual implementation handoff require so a clean clone is a complete, secure, documented,
and independently verifiable local-development starter rather than a collection of unproved components?

## Must decide

- Define vertical implementation slices, EPIC/TICKET/TASK ownership under the verified local lifecycle, dependency ordering, acceptance demonstrations,
  and explicit exclusions without turning this Wayfinder record into executable work.
- Define exact production-code Unit coverage, meaningful Integration boundaries, limited high-value Functional and
  browser journeys, concurrency probes, negative security cases, and the boundary between tests and tooling checks.
- Define static analysis, architecture, formatting, migration, frontend, OpenAPI, dependency, secret-scan, and
  vulnerability gates, plus how warnings, skips, and unavailable infrastructure are reported.
- Define clean-clone setup, deterministic Compose boot, migration, administrator bootstrap, worker/scheduler/hub
  health, build, teardown, persistence, worktree isolation, and human UAT evidence.
- Define complete documentation for environment variables, local URLs, credentials/bootstrap, API/OpenAPI,
  workers, schedules, failures, realtime subscriptions, SPA development, troubleshooting, and safe cleanup.
- Define security acceptance for tokens, cookies, origin/CSRF, authorization, enumeration, throttling, secrets,
  audit, queue replay, Mercure subscriptions, and dependency boundaries.
- Require the private Symfony OpenAPI export and focused checks against actual web responses under WF-003. Do
  not require a tracked spec, Swagger UI, or generated client without a concrete consumer need. Verify JWT and
  refresh behavior, unauthorized-operation and private-subscription rejection, invitation-led bootstrap, scheduled
  recovery, overlap and failure recovery under the accepted WF-005 through WF-008 contracts.
- Require the shared frontend package and editable Symfony shell under WF-009, not a source copy or manifest.
  Downstream starters own their backend and framework integration.
- Define the repository-owned `./bin/build` acceptance role while keeping release, publication, deployment, and
  production-readiness qualification separate.

## Resolution boundary

This ticket may settle the handoff and evidence contract and link the accepted EPIC, requirement TICKETs, and
approved TASKs under the verified [local lifecycle](../../CONVENTIONS.md). Existing legacy PRD/ticket references
remain valid. This routing clarification settles no open decision. It may not implement, commit generated runtime
evidence, publish, release, deploy, or archive this map as a completion side effect.

## Proposed Symfony TASK: Qualify the shared frontend candidate

[TASK-00009](../../tasks/archive/00009-TASK.md) is the implementation record under
[TICKET-00014](../../tickets/archive/00014-TICKET.md) and [EPIC-00003](../../epics/archive/00003-EPIC.md). John approved these
parents, implementation, and the exact revised archive transfer. This planning handoff does not start execution. It covers the Symfony-owned part of [Agent OS TASK-00598](https://github.com/johnnickell/fight-agent-os/blob/19283aea9109f12769ce729c01b8a788fde1504b/planning/tasks/00598-TASK.md),
not the full AccessControl starter. Symfony owns the shell, HTTP/API and security composition, persistence,
and local delivery adapters. Use Symfony/Twig for the shell where appropriate, React/Bootstrap for the app,
and only qualified released public Composer contracts for Fight Common and Fight AccessControl. Preserve the
web JSON middleware/bare-Kernel console split and `handle()`/`respond()` ownership. Do not copy package code,
add a Fight bundle, fork the shared UI, or carry over Agent OS Planning/Workflow or Tailwind.

See the [release evidence and proposed journey-to-Symfony contract mapping](../research/WF-001-task-00598-release-and-journey-evidence.md).
It distinguishes the installed Symfony dependencies from the current releases and the unqualified frontend pack.

### Scoped dependency decision and adopted contracts

- John approved reusing the AccessControl v0.11.0 / Common v1.5.1 release evidence and qualifying only the
  contracts TASK-00009 uses. Review both repos' Composer manifests and locks; change only what needs changing.
  Symfony's focused checks, not Composer resolution, qualify behavior. Full [WF-001](WF-001-released-package-contract-audit.md)
  stays open but is not a prerequisite for this slice. No unrelated Wayfinder gate changes.
- The local backend contracts below apply the relevant boundaries of [WF-003](WF-003-adr-http-openapi-contract.md) for HTTP/OpenAPI;
  [WF-004](WF-004-doctrine-persistence-bootstrap-contract.md) for persistence, transactions and invitation-led CLI
  bootstrap; [WF-005](WF-005-authentication-account-security-contract.md) and [WF-006](WF-006-principal-authorization-mapping.md)
  for session/CSRF, principal and permission admission; [WF-007](WF-007-async-scheduling-realtime-contract.md)
  for local delivery, including what runs after commit; [WF-008](WF-008-complete-http-operation-matrix.md) for the
  exact wire operations and list contract. Apply [WF-002](WF-002-local-development-runtime-contract.md)'s accepted
  local isolation rules. The packed UI does not supply or settle these contracts.
- The [approved WF-009 delivery choice](WF-009-react-spa-architecture-journeys.md#approved-frontend-delivery-for-task-00598)
  replaces the source-copy and copy-manifest requirements for TASK-00598 only. The decisions below settle the
  receiving slice without closing or advancing the broader Wayfinder decisions.

#### API and admission

Use the [accepted supplier's API route declaration](https://github.com/johnnickell/fight-agent-os/blob/cdee9f7d88058e05f97fb9714ea439ba99604869/config/routes/01-api-v1.php)
only for the following same-origin `/api/v1` subset. Its matching Actions and packed client decoders own the
reference method, declared fields, status and safe JSON shape; map them in Symfony Actions/Responders. Use one
Symfony-owned OpenAPI document from local declarations and released package schema carriers; expose only the form
validation contracts required by the client, not the full spec. Check actual responses against the installed
candidate. If supplier and released package contracts conflict, stop and report the specific mismatch rather than
inventing a field or weakening enforcement.

| Browser journey | Route subset (relative to `/api/v1`) | Symfony contract |
| --- | --- | --- |
| Authentication and password | `GET /auth/csrf`, `GET /validations/{form_name}`, `GET /me`; `POST /auth/{login,activate,refresh,logout,password-reset,password-reset/complete,password/change}` | Call public `UserAuthentication`, `SessionLifecycle`, `PasswordManagement` and `RequestPasswordReset` as applicable. Keep reset request responses generic, require current principal for password change, keep activation/reset one-use and preserve the client credential-link contract. |
| Invitations and Users | `POST /invitations`; status `GET`, retry/resend `POST`, email correction `PATCH` on the supplier's invitation paths; `GET /users` and detail; enable/disable/restore `POST`; role assignment/removal `PUT`/`DELETE` | Independent supplier-equivalent read/invite/manage/lifecycle/assignment permissions; distinct elevation admission; current target checks before trusted dispatch. No user delete UI/API in this slice. |
| Sessions | `GET /me/sessions`, `DELETE /me/sessions/{sessionId}`, `GET /users/{userId}/sessions`, `DELETE /users/{userId}/sessions/{sessionId}` | Bind self-service to the authenticated owner and reject revoking the current session from that page. Keep `READ_OWN_SESSIONS`/`DELETE_OWN_SESSIONS` distinct from `READ_SESSIONS`/`DELETE_SESSIONS` and require an eligible admin target and bounded reason. |
| Roles and Permissions | `GET /roles` and detail, `GET /roles/{roleId}/permissions`, `GET /permissions` and detail; custom create `POST`, rename `PATCH`, remove `DELETE`; grant/revoke `PUT`/`DELETE` on membership pair | Independent `READ_ROLES`/`READ_PERMISSIONS` and exact mutation permissions. Membership reads actual stored assignments, distinct from the available catalog. Enforce managed-role/tier fences. For rename and removal, require the displayed revision and match Agent OS: stale displayed revision and later write conflict both return HTTP 409 with the safe `State conflict.` response. Reject stale writes without mutation; refetch authoritative state and require fresh confirmation, with no automatic retry. Apply ordered per-grant requests, not a new bulk endpoint; partial completion remains truthful and refetches authoritative membership. |

Establish request-scoped human identity from a verified bearer credential matched to a live user/session and current
permissions. Symfony owns authentication and explicit route/target admission before protected action work or dispatch;
use the released public authorization and safety contracts, not a requirement to import the optional subscriber or
reorder a default firewall without qualification. Deny by default; keep validation, safe 401/403/404/conflict outcomes
and redaction consistent with the selected routes. The browser keeps access and CSRF proof in memory only. Match the
supplier's same-origin HTTPS, exact Origin, Fetch Metadata when present, JSON and nonce-bound `X-CSRF-Proof` profile,
bounded admission and one-use rotation outcomes. Use Symfony-owned host-only Secure/HttpOnly/SameSite=Strict refresh and
nonce cookie identities with `/api/v1/auth` scope; use matching issuance/deletion and no credential in JSON except the
short-lived access result. Use separate worktree HTTPS hostnames and per-installation signing keys and secrets. Test
terminal expiry/revocation, stale authority, concurrent refresh conflict and logout without blind retries.

#### Persistence, audit and captured mail

Choose Symfony-owned Doctrine DBAL adapters, migrations and MySQL 8.4 per WF-002. Use one connection and the public
`TransactionalUnitOfWork` boundary for coupled account, session, grant/delivery, role-reference and audit writes.
Persist exact identities, recovery authority and activation origin, refresh generations/digests, and Role incarnation and
revision. Use transaction-duration locking or conditional writes where the package requires a fenced mutation. Enable
admin session-revocation audit in the same transaction; preserve the exact trimmed reason in the restricted audit record,
never the public event or self-service result. Users accept ID and Created ordering only. John approved Name in
addition to ID and Created for Roles and Permissions only. Apply the allowed ordering before paging, break ties by
ascending ID, and return totals for the same admitted query. Access Control search remains disabled. Make bootstrap
an idempotent, invitation-led CLI action, never public first-user setup.

Use Symfony Mailer with project-local Mailpit and package-owned recoverable invitation/reset delivery records. A bounded
Symfony CLI worker reads committed due work and invokes the public recovery/delivery operations; retain package claim,
retry and expiry semantics. A failure after commit leaves the invitation and current delivery state intact: reconcile via
authorized status, retry only eligible persisted work, and never blindly issue a second invitation. Reject external mail
configuration for this local acceptance path. Label captures as local and use synthetic identities. General Redis/Cron,
Mercure, email change and Agent workflows remain on the broader map, not added to satisfy this slice.

Use Omphalos and Fight CMS Legacy only as examples of Symfony-owned Doctrine configuration and Mailer DSN wiring;
do not copy private mappings, deployment settings or application behavior. Use Agent OS as the wire and package reference,
not the source of Symfony persistence, admission or presentation code.

### Proposed implementation acceptance

- [ ] **Released backend dependencies.** Apply TASK-00009's narrowed dependency gate and focused Symfony checks.
- [ ] **One packed candidate.** Obtain the Agent OS pack built after TASK-00128 (including TASK-00596/00597 and
  the human administration suppliers). Require the retained archive, source commit and SHA-256, and proof the real
  Agent OS app ran with those exact bytes. Symfony installs that same archive without repacking, loading runtime,
  types and styles through documented public exports only. No source copy, deep import,
  workspace-only link or symlink-only proof. Replace only superseded local paths. Route demonstrated package
  portability gaps to Agent OS; if bytes change, qualify the replacement in both consumers.
- [ ] **Real accounts and administration.** Drive the installed UI against Symfony routes and persisted data:
  login/current principal/logout, activation and invitations, password reset and change, and self-session list
  and other-session revocation. Exercise admin user list/detail, allowed lifecycle and role changes and separate
  other-user session administration; browse Roles and read-only Permissions; create, rename and remove eligible
  custom roles and grant/revoke eligible permissions. Verify confirmed changes against committed server state.
  Keep managed roles protected, enforce eligibility and distinct elevation authority, and offer no public
  self-registration or first-admin HTTP endpoint.
- [ ] **Server enforcement and sessions.** Check direct HTTP outcomes for anonymous, underprivileged, wrong-target
  and stale/revoked authority, including protected lists, managed roles and ineligible grants. Hidden controls
  are not enforcement. Verify separate self/admin session rights, current-session protection, cookie attributes,
  refresh/rotation/revocation/expiry and CSRF/origin checks against the approved contract. Denied mutations leave
  state unchanged; after authority changes the UI refetches current state and discards stale views. Keep credentials
  and authority snapshots out of persistent client storage and redact diagnostics.
- [ ] **Local mail only.** With isolated test identities and per-installation secrets, capture invitation,
  activation and password-reset messages locally and complete the applicable flows from them. Verify safe failure
  for invalid, expired or already-used credentials as defined by the contract. Label evidence as local capture;
  do not include delivery credentials, live recipients or production settings.
- [ ] **Symfony-owned presentation.** Show a distinct name, mark and theme through public configuration, and a
  useful Symfony-owned landing page reached through host navigation that uses shared controls without modifying
  package source. Check keyboard/focus, narrow/wide layouts and light/dark rendering on representative journeys.
- [ ] **Tables and navigation.** Use real multi-page Users, Roles and Permissions datasets. Follow TASK-00597's
  bounded request/URL contract: apply supported ordering across the authorized dataset before paging, use stable
  identity tie-breaks and return totals for the same authorized query, not the row count of one page. Check page,
  size and sort changes, empty results and changed totals; copied URLs, reload and Back/Forward restore supported
  options without duplicate reads or history loops and preserve unrelated host parameters. Validate input on the
  server independently, and discard stale results after query or authority changes. Free-text search stays off on
  all Access Control pages; even a URL with search text must not issue a search request. Document the public
  optional search callback/URL integration for host-owned queries without adding an Access Control search
  endpoint, projection or browser-side filtering.
- [ ] **Verification and handoff.** Run focused Symfony-owned Unit, Integration and Functional checks through
  `./bin/phpunit` for routing/response contracts, persistence/transactions, validation, authorization and session
  behavior; run the target asset build/CSP checks and scoped real-browser journeys. Run `./bin/planning-check`,
  `git diff --check` and the normal Symfony `./bin/build`, preserving exact Unit-only owned-production statement
  coverage. Reuse unchanged component evidence; if Agent OS package or docs change, require its owning checks
  and normal gate for those changes. Record exact source/artifact identities, results, warnings and limits in
  ignored evidence for independent Symfony Review/QA and the TASK-00599 handoff. Document clean local setup,
  tested backend/API compatibility, public extension points and local-versus-production limits.

Out of scope: package publication, real email enrollment or external delivery, production deployment, other
skeletons, product features, and later email-change, Agent/HMAC or managed-workflow features. No registry effect
or separate application readiness claim follows from this integration.

### Coordination

The initial handoff proposed an isolated Symfony worktree. The maintainer later selected the main checkout.
[TASK-00009](../../tasks/archive/00009-TASK.md#coordination) records the branch and current approved supplier archive.
Verify the archive SHA-256 before installing and use the same bytes through public exports. Do not push, publish,
merge or deploy under this handoff.

## Resolution

**Product clarification:** The repository is a Symfony project template for downstream teams to configure and deploy to their own environments. The original handoff below used “local starter” to describe its local Compose walkthrough and acceptance scope. That wording does not limit where downstream applications can run. The approved checks and exclusions are unchanged.

Closed. John approved the broader local-starter handoff, including the scope, sequence and evidence below.
Preserve the delivered TASK-00009 scope and distinguish existing evidence from new implementation checks.
The approved destination is [Complete the local Symfony AccessControl starter](../symfony-access-control-application-map.md#implementation-handoff).
[EPIC-00005](../../epics/archive/00005-EPIC.md) records the approved destination and complete requirement split. TASK planning
is next. This decision authorizes no implementation and does not unblock unrelated work.

### Accepted handoff scope and order

John approved one follow-up EPIC for completing the **local starter**, not rebuilding the delivered account slice or
certifying production deployment. Keep the existing Flex/diagnostics and `client/` move in their current records;
the handoff does not authorize them or absorb them into the new EPIC. Proposed sequence for requirement planning:

| Slice | Outcome and evidence that matters |
| --- | --- |
| Local foundation and database layout | Reuse authorized foundation work. Move the migration files after TASK-00010 and TASK-00011 without breaking migration identity; configure the approved seeds and XML paths. Qualify checkout-owned HTTPS, isolated storage, and the services each slice actually needs. Redis may support optional cache pools; do not reintroduce Redis wake-ups for credential delivery. |
| ORM persistence and first-admin continuity | Use the EntityManager-backed unit of work and XML mappings under WF-004. Preserve coupled audit, exact-state writes and durable bootstrap progress. Verify isolated migration, write rollback and competing-writer outcomes, and resume the same invitation across independent commits. |
| API firewall and account compatibility | Use the existing 36 operations, the WF-005 Symfony firewall and WF-006 adapter permission checks. Prove the real web entrypoint preserves packed client responses, bearer/no-bearer admission, refresh rotation, and target denials. Use the private OpenAPI export and check it against actual responses. No new account routes or UI rebuild. |
| Scheduled delivery and private realtime | Qualify the database-backed minute scan, overlap and restart recovery. Add only the approved domain events, fetch stream and `rtt` contract. Prove current topic admission, reconnect/refetch and hub closure at token expiry before publishing payloads. No credential realtime, Agent endpoints, or general-purpose event feed. |

Separate independently reviewable work in the later TICKET/TASK phases; this is not a dependency graph or execution
plan. Reuse qualifying evidence instead of repeating full delivery checks. Keep package contracts, the shared React UI,
and existing wrapper/build authority. Use one end-to-end clean-clone demonstration for the assembled starter, not a
new certification lane.

### Required acceptance evidence

- Each implementation TASK uses the normal `./bin/build` gate and preserves exact Unit-only coverage of owned
  production statements, existing hosted checks, and independent Review and applicable QA. Add focused integration
  or behavior checks for changed risks, not another suite or duplicated qualification. Record failures, warnings,
  limitations and unavailable checks; missing required evidence is not a pass.
- The assembled starter gets one clean-clone demonstration using repository wrappers: prepare the checkout and
  locked dependencies, migrate the named database, start required local services, bootstrap a synthetic first
  administrator, build and run representative browser journeys, then stop and restart without losing stored state.
  Use a second isolated worktree for the accepted concurrent-isolation check, not a second full certification run.
- Require focused evidence on real boundaries: migration history and interrupted bootstrap, two-connection writes
  and rollback, actual HTTPS/firewall/refresh behavior and the private OpenAPI export, scheduler overlap and
  restart, and Mercure topic admission and closure at token expiry before enabling publication. Use synthetic
  local identities and mail; never include credentials or raw private payloads in evidence.
- Update the operator documentation for setup, keys, bootstrap, workers, failures, realtime and safe cleanup; let
  the owner walk the local setup and recovery flow. This is local acceptance only, not production readiness,
  release or deployment. Do not add a tracked generated spec, Swagger UI, or another frontend prototype.
