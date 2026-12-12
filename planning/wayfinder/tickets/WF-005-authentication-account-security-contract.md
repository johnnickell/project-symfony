# WF-005 — Authentication and Account Security Contract

**Labels:** `wayfinder:grilling`
**Mode:** HITL
**Status:** Closed
**Gate:** Satisfied; John approved the firewall handoff and carried-forward account behavior.
**Map:** [Symfony AccessControl Starter Application](../symfony-access-control-application-map.md)
**Depends on:** WF-003, WF-004

## Question

What complete browser and API authentication contract should Symfony Security enforce for human account
lifecycle workflows without weakening the released AccessControl semantics?

## Must decide

- Define JWT issuance and validation, claims, signing-secret rotation, clocks, issuer/audience, access-token
  lifetime, and authoritative user/session revalidation. Use the approved server-only shared secret.
- Define Symfony Security firewalls, authenticators, user loading, stateless/stateful boundaries, entry points,
  denial responses, and trusted-proxy handling.
- Define refresh-cookie issuance, host/path/same-site/security attributes, single-use rotation, concurrent reuse,
  family revocation, expiry, and audit behavior.
- Define exact method, content type, CSRF/origin and fetch-metadata policy for refresh, logout, and other
  cookie-authenticated mutations, plus the allowed CORS boundary.
- Define login, logout, invitation activation, account activation, password reset, email-change request and
  confirmation, credential change, and session-revocation semantics, including enumeration resistance.
- Define delivery-token lifetime, one-time use, replay, throttling, generic responses, and safe failure handling.
- Keep short-lived access tokens in client memory; issue refresh credentials only in Secure, HttpOnly cookies;
  rotate on use, detect reuse, and fail closed on replay, revocation, expiry, or concurrent rotation loss.
- Rate-limit authentication and recovery by appropriate account/source dimensions and forbid secrets, bearer tokens,
  refresh credentials, reset/activation credentials, or raw request material in logs and diagnostics.

## Resolution boundary

This ticket settles security behavior and adapter responsibilities. It may not implement firewalls, controllers,
cookies, mail, keys, or persistence; assign fine-grained resource permissions; or finalize the endpoint matrix.

## Resolution

Closed. John approved the authentication contract below. WF-003 and WF-004 provide the accepted HTTP and
persistence boundaries; their prototypes do not prove runtime authentication or account security.

### Accepted firewall direction

John chose Symfony Security for the wider starter. One stateless firewall matches `/api` and its descendants.
Its API Authenticator verifies the bearer JWT on the incoming request and establishes the authenticated identity
in Symfony's Security context; downstream code consumes that context rather than parsing the bearer token again.
Preserve current User/session and authority checks through released AccessControl contracts. A valid signature
alone is not current account authority. Reserve `/mcp` for a separate future firewall and HMAC authenticator when
Agent support is approved. No MCP exposure, Agent implementation, or firewall change is authorized here.

### Accepted API access default

John approved requiring an access JWT by default, with explicit method-and-route exceptions for approved flows
that begin without one (for example sign-in, recovery and refresh). These routes remain on the same firewall and
must enforce their own applicable origin, CSRF, cookie or one-time credential checks. This does not finalize the
endpoint matrix.

### Accepted access JWT lifetime and live checks

John approved retaining the 15-minute access JWT and checking the current User and session on every protected
request. A valid token does not bypass revocation or changed account authority.

Match the current [Fight Agent OS access JWT claim profile](https://github.com/johnnickell/fight-agent-os/blob/develop/src/Adapter/Security/AccessToken/AccessJwt.php).
Preserve released AccessControl claims (`sub`, `sid`, `type`, `auth_version`, `iat`) and expiry (`exp`); the Symfony
signing adapter adds and validates `iss`, `aud`, `jti` and `nbf`, using local issuer and audience values. Do not put
roles or permissions in the API claim set. Matching claims does not mean sharing keys, trusting another app's tokens,
or importing Agent OS key-rotation behavior. John approved a Symfony-specific optional `rtt` claim carrying a separately
signed Mercure subscriber JWT with the same `exp`; see [WF-008](WF-008-complete-http-operation-matrix.md#accepted-subscription-token-issuance).
Its topic claims apply only to the hub and are not API authorization. Keep both tokens in browser memory and out of logs.

### Accepted JWT signing boundary

John chose server-only symmetric JWT signing for the wider starter. Symfony is the only issuer and verifier.
Use a distinct signing secret per installation; never send it to the browser or expose it through frontend
configuration or logs. Keep it separate from any future Agent HMAC credential. The current dev slice reads
it from a local key file (`var/account/access.key` by default). Asymmetric signing and separate verifiers
are out of scope unless a later requirement calls for them. John approved immediate invalidation of existing access
JWTs when the signing secret rotates: do not accept the retired secret during a grace period. A browser may obtain
a new access JWT through normal refresh only if its refresh session is still valid. Secret rotation does not itself
revoke sessions; handle incident-driven session revocation separately.

### Accepted refresh outcomes

John approved preserving the [released AccessControl distinction](https://github.com/johnnickell/fight-access-control/blob/6258682512e2c8d76a3fa655dd633167bd8f55b6/docs/user-authentication.md):
a successful refresh replaces the refresh cookie and returns a fresh access JWT. The request presents the current
refresh cookie and applicable CSRF proof; it does not require or send an access JWT. A bounded concurrent refresh
conflict returns no tokens and does not revoke the session; Symfony changes no cookies
and the client does not automatically retry. When the package classifies reuse as terminal replay, it commits
revocation of the affected refresh family before returning an authentication refusal. Require sign-in again.
Do not classify storage or uncertain commit faults as terminal replay or as proof of rollback.

### Accepted browser origin and cookie boundary

John approved same-origin browser account flows with no cross-origin access by default. Keep refresh credentials
in host-only Secure, HttpOnly, SameSite=Strict cookies, scoped to `/api/v1/auth` as in the current slice. Require
exact Origin and the existing nonce-cookie-bound CSRF proof for cookie-authenticated mutations. Preserve the
current Fetch Metadata check when present. These checks supplement authentication and do not authorize a target.

Trust no proxy or forwarded headers by default. Downstream deployments that need a reverse proxy must configure
explicit proxy addresses or ranges and only the headers that proxy sets, through environment-backed Symfony
`framework.trusted_proxies` and `framework.trusted_headers`. Do not trust arbitrary clients. Before enabling that
mode for account routes, qualify exact-origin and HTTPS checks with the configured proxy; the current local account
slice retains direct HTTPS and its existing forwarded-header rejection.

### Accepted firewall handoff

Keep a single stateless `/api` firewall. Require validated bearer identity by default; keep the approved
no-JWT flows on that firewall as explicit method-and-route exceptions. Only activate the JWT authenticator
where the route uses bearer authentication. The exception does not permit an alternate credential: refresh
still uses the current refresh cookie and CSRF proof, and its [existing admission](../../../src/Adapter/Http/Security/Account/CookieMutationAdmission.php)
rejects an `Authorization` header. This preserves the cookie route's own refusal rather than letting an expired
JWT trigger the bearer authentication entry point. WF-008 records the exact route list and status contract.

Carry forward the [accepted account slice](WF-010-implementation-handoff-acceptance-contract.md#api-and-admission)
for invitation-led activation, generic recovery responses, one-time credentials, throttling, safe denials, and
secret redaction. Public registration and email change remain deferred under WF-001. Do not reopen released
AccessControl lifecycle behavior or add a browser session store. WF-006 owns permission and target policy.

Require later checks through the configured web entrypoint: filter order, missing or rejected bearer credentials,
no-JWT route admission, fresh User and session checks, and preservation of refresh responses and cookie changes.
These are implementation checks, not claims about the currently running app.

### Persistence dependency

[WF-004](WF-004-doctrine-persistence-bootstrap-contract.md#resolution) records the approved ORM direction and the
`EntityManager`-backed `TransactionalUnitOfWork`. Authentication still consumes released AccessControl contracts;
this decision authorizes no repository conversion or firewall implementation.
