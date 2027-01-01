# WF-008: HTTP operation matrix for the existing account API

## How to read this matrix

This note records the original `dev` API baseline. See the [private export](../../../docs/engineering/ACCOUNT_CLIENT.md#account-api)
for the current `local` routes and their Action and Responder declarations.

Start from the current `dev` account API; do not create endpoints just because a package exports a capability. The [Symfony route declarations](../../../config/routes.php) own paths, methods and Actions. The [wire descriptions](../../../scripts/account-openapi-contract.php) own per-operation request and response schemas, headers and envelopes, and are part of each row by its operation ID; this note does not copy those schemas. The [exporter](../../../scripts/account-openapi.php) combines local descriptions with the installed package schema carriers. A fresh `./bin/exec php scripts/account-openapi.php` produced 36 operations and parsed equal to the retained local export. These are declared outcomes, not claims that the web entrypoint returns every result. Paths below are relative to `/api/v1`; prepend `account_` to the ID column. For Role detail, `{roleId}` is the document's placeholder spelling; the existing detail route binds `{recordId}` for the same URI shape.

`B` = current bearer identity; after the WF-005 firewall change, JWT enforcement is the default. `C` = nonce cookie and CSRF proof, no bearer; `C+R` = additionally requires the refresh cookie. Logout admits credential-free cleanup after its CSRF checks. `—` means no access JWT or session credential is required, not that origin/shape admission is bypassed. Read permissions never imply mutation authority. The existing `dev` scope is not expanded.

## Authentication and self-service

| Method / path | Operation ID suffix | Admission | Released target or local composition | Declared status |
| --- | --- | --- | --- | --- |
| GET `/auth/csrf` | `csrf` | — | Local nonce-bound proof | 200,400,403,500 |
| GET `/validations/{formName}` | `form_schema` | — | Local allowlisted form shape only | 200,400,403,404,500 |
| GET `/me` | `me` | B | Current principal and `GetUserById` | 200,400,401,403,500 |
| POST `/auth/login` | `login` | C | `UserAuthentication::login` | 200,400,401,403,429,500 |
| POST `/auth/activate` | `activate` | C | `UserAuthentication::activate` with invitation credential | 200,400,403,409,422,429,500 |
| POST `/auth/refresh` | `refresh` | C+R | `SessionLifecycle::refresh` | 200,400,401,403,409,429,500 |
| POST `/auth/logout` | `logout` | C | `SessionLifecycle::logout` if refresh cookie is present | 200,400,403,409,429,500 |
| POST `/auth/password-reset` | `password_reset` | C | `RequestPasswordReset`, generic acknowledgement | 200,400,403,429,500 |
| POST `/auth/password-reset/complete` | `password_reset_complete` | C | `PasswordManagement::resetPassword` with one-time credential | 200,400,403,409,422,429,500 |
| POST `/auth/password/change` | `password_change` | B | `PasswordManagement::changePassword`, target from principal | 200,400,401,403,409,422,429,500 |
| GET `/me/sessions` | `own_sessions` | B + `READ_OWN_SESSIONS` | `ListActiveSessions` for caller | 200,400,401,403,500 |
| DELETE `/me/sessions/{sessionId}` | `revoke_own_session` | B + `DELETE_OWN_SESSIONS` | `RevokeSession`, not the current session | 200,400,401,403,409,500 |
| GET `/users/{userId}/sessions` | `other_sessions` | B + `READ_SESSIONS` | `ListActiveSessions` for admitted target | 200,400,401,403,500 |
| DELETE `/users/{userId}/sessions/{sessionId}` | `revoke_other_session` | B + `DELETE_SESSIONS` | `RevokeSession`, admitted target and required admin reason | 200,400,401,403,409,500 |

Keep existing throttle, nonce proof, exact origin, one-time grant and live session checks. Successful refresh rotates the cookie; conflict changes no cookies and is not retried automatically. Completed reset and password change revoke applicable sessions. Admin revocation stores the reason in restricted audit, not the success event. The optional `rtt` claim from WF-008 goes only inside a newly issued access JWT; it adds no endpoint, response property, or authorization exception. The separate same-origin hub stream accepts only the inner token. See [WF-005](../tickets/WF-005-authentication-account-security-contract.md#resolution) and [WF-007](../tickets/WF-007-async-scheduling-realtime-contract.md#resolution).

## Invitations and Users

| Method / path | Operation ID suffix | Admission (all B) | Released target | Declared status |
| --- | --- | --- | --- | --- |
| POST `/invitations` | `invitation_issue` | `INVITE_USERS`; `ASSIGN_SUPER_ADMIN` and confirmation for elevation | `InvitePendingUser`, then separate `AssignRoleToUser` | 201,400,401,403,409,422,429,500,503 |
| GET `/invitations/{userId}` | `invitation_status` | `READ_USERS` | `FindInvitationDeliveryStatus` | 200,400,401,403,404,500 |
| PATCH `/invitations/{userId}/email` | `invitation_email` | `MANAGE_USER_INVITATIONS` | `CorrectPendingInvitation` | 200,400,401,403,409,429,500,503 |
| POST `/invitations/{userId}/resend` | `invitation_resend` | `MANAGE_USER_INVITATIONS` | `ResendInvitationDelivery` | 200,400,401,403,409,429,500,503 |
| POST `/invitations/{userId}/retry` | `invitation_retry` | `MANAGE_USER_INVITATIONS` | `RetryInvitationDelivery` | 200,400,401,403,409,429,500,503 |
| GET `/users` | `list_users` | `READ_USERS` | `ListUsers` | 200,400,401,403,500 |
| GET `/users/{recordId}` | `read_users` | `READ_USERS` | `GetUserById` | 200,400,401,403,404,500 |
| POST `/users/{userId}/disable` | `user_disable` | `DISABLE_USERS` | `DisableUser` | 200,400,401,403,404,409,500 |
| POST `/users/{userId}/enable` | `user_enable` | `ENABLE_USERS` | `EnableUser` | 200,400,401,403,404,409,500 |
| POST `/users/{userId}/restore` | `user_restore` | `RESTORE_USERS` | `RestoreUser`, explicit restoration state | 200,400,401,403,404,409,500 |
| PUT `/users/{userId}/roles/{roleId}` | `user_role_put` | `MANAGE_USER_ROLES`; separate elevation admission where applicable | `AssignRoleToUser` | 200,400,401,403,404,409,500 |
| DELETE `/users/{userId}/roles/{roleId}` | `user_role_delete` | `MANAGE_USER_ROLES` | `RemoveRoleFromUser` | 200,400,401,403,404,409,500 |

Invitation issuance has two independent commits, not a single all-or-nothing endpoint. `201` confirms the admitted account/assignment and recorded work, not mail receipt. Recovery acts on eligible persisted work; do not issue a new account after incomplete or uncertain issuance. Keep exact target and lifecycle eligibility, Role reference and last-admin safeguards. No HTTP User deletion. Published User and membership events are restricted to the approved WF-007 allowlist after commit.

## Roles and Permissions

| Method / path | Operation ID suffix | Admission (all B) | Released target or local composition | Declared status |
| --- | --- | --- | --- | --- |
| GET `/roles` | `list_roles` | `READ_ROLES` | `ListRoles` | 200,400,401,403,500 |
| GET `/roles/{roleId}` | `read_roles` | `READ_ROLES` | `GetRoleById` | 200,400,401,403,404,500 |
| POST `/roles` | `role_create` | `CREATE_ROLES` | `CreateCustomRole` | 201,400,401,403,409,500 |
| PATCH `/roles/{roleId}` | `role_rename` | `UPDATE_ROLES` | `RenameCustomRole`, displayed revision | 200,400,401,403,404,409,500 |
| DELETE `/roles/{roleId}` | `role_remove` | `DELETE_ROLES` | `RemoveCustomRole`, displayed revision and confirmation | 200,400,401,403,404,409,500 |
| GET `/roles/{roleId}/permissions` | `role_membership` | `READ_ROLES` + `READ_PERMISSIONS` | Local exact membership projection from `GetRoleById` and `GetPermissionById` | 200,400,401,403,404,500 |
| PUT `/roles/{roleId}/permissions/{permissionId}` | `role_grant` | `MANAGE_ROLE_PERMISSIONS` | `GrantPermissionToCustomRole` | 200,400,401,403,404,409,500 |
| DELETE `/roles/{roleId}/permissions/{permissionId}` | `role_revoke` | `MANAGE_ROLE_PERMISSIONS` | `RevokePermissionFromCustomRole` | 200,400,401,403,404,409,500 |
| GET `/permissions` | `list_permissions` | `READ_PERMISSIONS` | `ListPermissions` | 200,400,401,403,500 |
| GET `/permissions/{recordId}` | `read_permissions` | `READ_PERMISSIONS` | `GetPermissionById` | 200,400,401,403,404,500 |

Preserve displayed Role revisions, managed Role and tier restrictions, and the existing safe 409 for stale intent or later write conflict. Refetch and reconfirm; no blind replay. Role membership writes apply one desired change at a time, not a bulk snapshot. The catalog list routes keep bounded `page`, `per_page`, `sort` and `order`. Sort the full authorized result before paging, with stable ID ties and totals for the same query. Users accept ID and Created; Roles and Permissions also accept Name. No search or cursor paging. Audit stays coupled to the owning write; realtime is limited to approved events and audiences. No Permission definition CRUD or publication.

## Deliberate non-HTTP scope

Use the [full package inventory](WF-001-v0.11.0-operation-inventory.md), [retained member comparison](WF-001-v0.11.0-member-delta.md) and [accepted WF-001 boundary](../tickets/WF-001-released-package-contract-audit.md#resolution) for package operations not mapped above. First-admin bootstrap and future managed policy, Feature and Agent administration use operator CLI; invitation/reset discovery, delivery and expiry use protected workers. General delivery status is operator/composition scope. Audit storage, transactions, permission resolution and feature availability are composition, not generic endpoints. Do not add public registration, email change, User delete, Permission CRUD, Agent HTTP/MCP or a generic event feed. Optional future machine reads need separate approval.

## Handoff and evidence limit

The route and schema sources, the [accepted account journeys](../tickets/WF-010-implementation-handoff-acceptance-contract.md#api-and-admission), and the per-family rules above are the proposed matrix authority together. Do not treat this as a per-route runtime verdict. In later implementation, verify actual routes and declared statuses and payloads against the packed client, including the default firewall, explicit no-JWT exceptions, denied target, concurrent/conflict, throttled, post-commit uncertainty and refresh-cookie behavior. Verify the SSE reconnect, topic checks and hub expiry separately. No route, event, controller or UI was added in this pass.
