# Architecture

Fight Symfony Starter is a Symfony-native application foundation, not the implementation home of Fight packages.
[Foundation](planning/FOUNDATION.md) distinguishes existing capabilities from planned integrations.

## Ownership and dependencies

Keep `App\` mapped directly to `src/`, with dependencies pointing `Adapter → Application → Domain`.
Preserve the existing source organization; introduce a layer or capability only when an accepted use case needs it.

- Domain owns business concepts, state, invariants, values and policy. It may use stable public package Domain
  types, but not Application, Adapter, framework, transport, persistence or external-service implementations.
- Application coordinates commands/queries through injected inward capabilities. It may consume public package
  Domain/Application contracts, but not concrete Symfony, persistence, HTTP or provider implementations.
- Adapter owns Symfony HTTP, security, persistence, presentation and external-service integration. Composition
  under `config/`, the Kernel and entrypoints may know concrete types; business code may not locate services.

Fight Common and Fight AccessControl are Composer packages. Use their public messages, handlers, events, safe
Views and capabilities directly when they express the use case. Never copy package behavior, reach into internals,
rename upstream APIs or introduce forwarding wrappers merely to hide their namespaces. Package changes belong
with their owners; dependency selection and integration belong here. Audit the installed contract before adding
bindings; another consumer's installed version is not this project's compatibility evidence.

## Owned orchestration

An owned Application use case is justified only when all of these are true:

1. An owning package does not already provide the behavior.
2. It enforces application-owned policy or coordinates real ownership boundaries.
3. It has observable input, outcome/failures and meaningful behavior tests independent of a transport.
4. It depends on injected inward capabilities, not concrete adapters or a service container.

Do not invent coordination for a presentation-only page. Keep state-based decisions with their Domain owner,
coordination in Application, and transport mapping in Adapter. CQRS implies no transaction, durable delivery,
retry, ordering, idempotency or exactly-once guarantee. Document each guarantee from the actual owning contract.

## Symfony composition

Symfony owns namespace loading, service definitions, aliases, autoconfiguration, compiler passes, environment
configuration and every persistence/presentation adapter. The Kernel loads the shared paths from
`config/parameters/paths.php`, then Symfony and bundle settings from `config/packages/` and its environment
directory. It then loads parameters
from `config/services.php`, Fight Common integration from `config/common/`, explicit AccessControl bindings
from `config/access/`, and project services from `config/application/`. In tests it loads `config/services_test.php`
last. Repository implementations and their package interface aliases live together in `config/application/repositories.php`.

Reuse shared registered services, handlers and buses. Do not construct a parallel service graph or use a
container in Domain/Application code. Service-aware routers and compiler passes are composition machinery.
Dispatch package and owned messages through configured bus pipelines, including nested orchestration; an empty
filter list does not authorize direct handler calls. Registration is neither execution nor authorization.

`public/index.php` explicitly wraps the bare Kernel with `AccountWebKernel`. Outside `/api/v1/` it uses Fight
Common's Symfony JSON middleware. Account JSON follows the ordered admission and validation flow below.
The web adapter emits the packed client's exact `Cache-Control: no-store` for those non-cacheable JSON responses;
Symfony otherwise adds `private`. The adapter preserves the response cookies. Console and production boot checks
use the bare Kernel. Keep test-only JSON routes and messaging fixtures out of production.
Existing lazy messaging visibility is owned adapter behavior, not permission to expose every service.

## Transport and future integrations

Use `handle()` on HTTP Actions and `respond()` on Responders under the [engineering standards](docs/engineering/STANDARDS.md#http).
Actions declare Symfony routes on `handle()`. Follow the URL under `Action/Api/V1/`. For example,
`/api/v1/me/sessions` maps to `Me/Sessions/ListOwnSessionsAction`. Put its presentation under
`Responder/Api/V1/`, sharing a Responder where contracts match. Symfony discovers conventional Actions and
Responders by namespace and autowires their dependencies. Keep special arguments and development-only
controllers explicit. Configuration imports the web and account API routes in every environment.
Only the unenrolled `dev` loopback edge enables private web diagnostics. The web entrypoint otherwise pins
debug off and uses the ordinary composition even if the selected dotenv environment is `dev` or `test`.
Isolated tests boot the test Kernel explicitly. The [ClientAppAction](src/Adapter/Http/Action/Web/ClientAppAction.php)
passes the configured application name to the [ClientAppResponder](src/Adapter/Http/Responder/Web/ClientAppResponder.php).
The Responder renders the shell through Fight Common's `TemplateEngine` and sets its content security and referrer
headers. ClientAppAction serves browser deep links on a low-priority GET route that excludes API, MCP,
diagnostics, operational and asset paths.
Serving the shell runs no business use case and grants no authority.

The browser runs `/dist/bootstrap.js` first to remove private link material from the URL using the shared package's
public readers, then loads the Symfony workspace from `/dist/app.js`. That entry owns navigation, branding and the
landing page. The packed library owns the memory-only account session and shared screens and requests same-origin
`/api/v1` JSON. Browser presentation checks never authorize server work. Exact API envelopes, errors, OpenAPI and worker guarantees remain with their accepted local requirements and
Wayfinder decisions.

The account API implements CSRF bootstrap, public credential form metadata, login, current principal, refresh,
logout, activation, password reset request and completion, and password change.
CSRF bootstrap checks the configured HTTPS authority, reuses a valid host-only nonce and returns a non-cacheable,
short-lived proof. A proof is not authentication. Cookie mutations check exact Origin, Fetch Metadata when present,
JSON and the nonce-bound proof before package work. A separate connection commits rolling peer and endpoint budgets
before dispatch and commits the package login's canonical-email budget regardless of the account transaction outcome.
It stores only keyed bucket identifiers and bounded timestamps. This is local admission, not production protection.

The package owns authentication, access issuance, refresh rotation and logout. Symfony maps the access result to
no-store JSON and refresh only to the scoped Secure/HttpOnly/SameSite=Strict cookie. A bounded refresh conflict
changes neither cookie and is not retried. A terminal refresh or admitted logout ends browser cookie authority;
an operational failure does not prove server revocation. One stateless Symfony firewall covers `/api` in every environment.
Only matched routes with an explicit real-method exception skip firewall authentication. Password change still
requires a live bearer principal, resolved by the Action after input validation.

For Actions with `#[JsonBody]` and `#[Validation]`, the successful request follows this order:

```text
HTTPS → AccountWebKernel → Symfony routing → stateless API firewall
  ├─ protected JSON → live bearer principal → IsGranted → AccountRequestAdmission: transport and body limit
  │  → Common decodes and validates → Action checks applicable target scope and dispatches
  ├─ login, activation and reset → AccountRequestAdmission: transport, nonce proof and body limit
  │  → Common decodes and validates → host rate checks → Action
  └─ password change → AccountRequestAdmission: exact-origin JSON, rate check and body limit
     → Common decodes and validates → Action resolves live bearer principal → password change
```

The firewall verifies signed access claims once and uses the package's public principal provider to resolve the
current User, session, Roles and Permissions. No JWT role or permission claim is used. The Symfony voter checks
exact permission declarations on that identity. Actions reuse the admitted principal for attribution and check
any conditional permissions or applicable target scope before dispatch. Routes that admit a target before
reading JSON retain that order. `/me` uses the configured query bus
for its safe User view. An admitted request can complete using that decision.
Permission changes apply to subsequent requests. Package transactions enforce target consistency, credential
validity, revisions and atomic audit.

Activation and reset use exact-origin, bounded JSON with the nonce proof and a purpose-specific link credential.
The reset request charges endpoint, peer and pseudonymous email budgets together and dispatches through the configured
command bus. It returns one acknowledgement without identifying an account or sending mail. For password change,
Symfony checks exact-origin JSON, charges the rate budget and passes the bounded form through Common validation.
Only then does the Action resolve the live bearer principal through the same package provider the firewall uses.
The target comes from that principal, not a cookie or body field.
All three password-setting paths check unmodified Unicode structure and the same pinned local corpus before
package work. The package owns grant redemption, activation with an ordinary session, and atomic password
replacement, session revocation and audit.
Completed reset and change issue no token; reset clears a browser cookie only if it belongs to the target account.

Symfony binds the account EntityManager, audit writer and refresh-session repository to the same named PostgreSQL
connection in every environment. The account unit of work runs the handler, flushes Doctrine, then commits that
connection. A failed operation rolls back its coupled writes and audit. A lost commit acknowledgement remains
uncertain; inspect persisted state rather than replaying the operation.

```text
account:           begin → locks, repository writes and audit → ORM flush → commit
account_admission: begin → admission counters → independent commit
```

Doctrine maps ordinary account records with [XML](database/schema/) and maps both package grant aggregates
directly. Repositories read current storage rather than reusing cached entities. Fenced updates execute
immediately so later queries in the same transaction see them. The [mapping guide](database/schema/README.md)
explains grant ordering, write order and the exact-SQL exceptions.
The session repository fences replacement by locking its current revision and writes the digest index in the same
transaction. The audit writer inserts the unchanged package payload in its caller's transaction;
it has no HTTP read path. The [checkout-owned HTTPS stack](docs/engineering/LOCAL_ACCOUNT.md) keeps PostgreSQL and
Symfony Mailer's capture transport on private networks with no host ports. Redis is optional for application
consumers, and the private Mercure hub is not wired to publish account events. The invitation and password reset cipher adapters seal recoverable material under the checkout key and separate
purpose contexts. The HTTP adapters use host-only refresh and nonce cookies and exact-origin JSON mutation checks.
The User adapter compares complete identity state under a row lock, protects
canonical and reserved email in one unique index, and writes new sessions under that same User lock. Session
owners must reference stored Users. Role and Permission mutations and User assignment writes share a single
catalog lock row held until account transaction completion. Under PostgreSQL READ COMMITTED, this lets a Role
removal see committed assignments without taking User locks; assignment writes take the catalog lock before
the User row. Permission tier changes use the same fence as grants. Role incarnations cannot be reused, even
after removal. Reset issuance and delivery updates lock the User before the latest reset generation. User
identity changes cancel reset authority and erase recoverable material in the same transaction. Reset history
retains grant and delivery IDs, the digest and both issuing authority counters. Activation also locks the User
before the latest grant. A savepoint couples predecessor revocation to successor insertion, so a successor
collision leaves the predecessor unchanged. Each generation retains its origin even after delivery material is
removed. Both grant repositories return only bounded work identities from due and expiry queries; they do not
claim or send mail. They share the User, session and audit connection.

The SMTP adapter maps a package delivery invocation to a fragment-only invitation or reset link. It reads
the User ID from the stored delivery generation. The environment supplies the transport DSN and sender.
Local development uses private Mailpit. A stable Message-ID identifies each purpose and generation.
The manual local-development Console worker reads due invitation and password-reset identities from
their repositories and dispatches the package Commands. Package handlers commit the delivery claim,
call the configured provider outside the transaction, then commit the outcome and its restricted
audit evidence. Expiry and retries use the package state machine. The CLI
reports dispatches, not delivery success; an interrupted run does not undo earlier commits. The opt-in local
Symfony Scheduler worker runs that same command in a fresh process each UTC minute. A checkout-local file lock
fences competing workers, and ticks that fall during a scan are discarded. Restart starts from the current
schedule and rediscovers committed work, not missed ticks. Scheduler progress is separate from provider results.
No synchronous mail subscriber or email-change binding is installed.

```text
Local operator ─────────────────────────────────────────┐
Symfony Scheduler → checkout lock → one UTC minute tick ─┴→ bounded local CLI
    → committed work lookup → package claim → configured SMTP transport → package outcome
```

A local operator passes an email address and `--confirm` to the native Symfony Console command
`access:bootstrap:admin`. An empty account store is eligible only with the checkout's fresh provisioning marker,
which is kept outside the database and revoked before restore. The shared AccessControl handler holds the PostgreSQL catalog fence through one commit for the required managed definitions,
pending User, both Role memberships, marked activation grant and permanent bootstrap evidence. The record survives
removal of the original User and grant. Delivery starts after commit. After an uncertain result, the operator
uses the original User ID with `access:bootstrap:invitation` to check the guarded record and current package
queries. Recovery acts only on the exact eligible marked generation. Replacement checks expiry in the write
that first changes the predecessor. Only the local Console exposes bootstrap and its recovery operations.

Protected session routes use independent permissions for self-service and cross-user reads and revocations.
Administrative admission checks the installed managed Role and Permission and the exact target before dispatch.
The released package session port verifies target identity. Session lists sort by creation then ID. They omit owner
IDs and unavailable device metadata
is shown as unknown. Only Logout ends the current session from its own browser. The package commits revocation
and restricted audit together; successful API responses and the package success event contain no reason.

Invitation status requires `READ_USERS`. Recovery requires `MANAGE_USER_INVITATIONS` and checks invitation
origin before dispatch. The package rechecks origin for correction. Retry and resend use the target User
lock for the starter’s bootstrap-only Console boundary until their package use cases provide it.
Retry only acts on an eligible generation; resend or correction can replace that generation, not the account.
HTTP status and recovery admit ordinary invitations. The package query reports the persisted delivery status.
The worker acts separately. Protected invitation requests use independently committed 60-second rolling
actor budgets, with an additional target budget for recovery.

HTTP issuance checks `INVITE_USERS` and, separately for a confirmed elevated invitation, `ASSIGN_SUPER_ADMIN`.
The two package transactions check the exact role and target before writing.
The commits remain independent; post-commit notification failures do not undo them. A safe incomplete response
reports only inspected state and never retries. A 201 additionally requires the intended membership, correlated
package audit and the safe delivery view.

The protected directory and catalogs use package queries and explicit safe views. Each catalog has its own
read permission; Role membership requires both Role and Permission read rights. As for active sessions, Doctrine
counts and fetches the page separately using the same filter. Pages sort the full set with a stable ID tie-breaker.
Concurrent writes can briefly change the count between reads.
User role labels resolve by exact ID and expose no
permission data. The workspace supplies the packed User detail with its administration service and an outcome
callback, so it can show the result of a confirmed change alongside refreshed state. User lifecycle and assignment
Actions require exact permissions and confirmation before dispatch. Disablement uses the package's eligibility
and audit rules. Assigning Super Admin requires a separate permission and confirmation. The existing exact
target and Role compatibility checks remain during assignment until the package assignment use cases replace
them.

Custom Role Actions check the exact mutation permission and dispatch directly. The released handlers own target
eligibility, revision checks, membership changes and audit.
Rename and removal map stale displayed revisions and later write conflicts to the same safe HTTP 409. Grant
and revoke carry a single confirmed desired membership, not a bulk change; a no-op does not create a second
mutation audit record. Acknowledgements do not carry authority snapshots. The workspace holds the packed Roles
page's pending permission operation across authority refresh. With fresh read access in the same table visit,
the pack reopens the panel and reads committed membership. A table query change discards the pending reread,
not the server operation. The client does not retry the write. The private OpenAPI export combines the `local` route collection with
operation attributes on Actions, response attributes on Responders and released AccessControl component schemas.
After host admission, `AccountRequestAdmission` calls Fight Common v2.2.0's `SymfonyValidationSubscriber` once.
For `#[JsonBody]`, the subscriber decodes the bounded JSON and applies the resolved Action's `#[Validation]`
rules. Operations that need to check a target before validating the rules use Common's decoder and validator
separately in the Action.

All five named browser forms use the Common subscriber. Nested JSON values return a generic HTTP 400 without
field details. Browser-safe scalar rule failures can still return `data.fields`; private rule failures keep
their generic errors. When a rejected login would show password feedback but no email error, the host uses
Common's decoder to re-read the already bounded body and check that the email is canonical before showing that
feedback. Common only puts decoded values in the request bag on success, so this error-only re-read is not a
local parser or a second rule pass. The build exports the declarations to private schemas, which the validation
endpoint serves to React Foundation for Formik.

New schemas, mappings, repositories, migrations, records and presentation models belong here, but implementation
requires an accepted, authorized TASK. Preserve legacy requirement authority under
[planning conventions](planning/CONVENTIONS.md#hierarchy-and-identities). No login, database, browser, release or
visibility transition follows from these architecture conventions alone.
