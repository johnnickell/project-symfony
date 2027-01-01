# TASK-00598: Symfony release and journey evidence

## What is verified

Symfony's [Composer manifest](../../../composer.json) and [lock](../../../composer.lock) select AccessControl
`^0.8` at v0.8.0 (`319738255e682d587642b67856039f882b9588d6`) and Common `^1.4` at v1.4.0
(`87b9580c072f3149d574e09865daa79620c92118`). Composer source/dist references match the peeled upstream tags
and [AccessControl](https://repo.packagist.org/p2/johnnickell/fight-access-control.json) /
[Common](https://repo.packagist.org/p2/johnnickell/fight-common.json) registry metadata. AccessControl v0.8.0
requires Common `^1.3`; the locked pair satisfies that declaration. This checkout's installed Composer metadata
under `vendor/composer/installed.json` matches both lock entries. No clean install or Symfony runtime test was run.

Packagist currently lists **AccessControl v0.11.0 and Common v1.5.1** as the newest stable releases. These are
not Symfony's locked versions. AccessControl `^0.8` excludes v0.11.0, whose [released manifest](https://github.com/johnnickell/fight-access-control/blob/6258682512e2c8d76a3fa655dd633167bd8f55b6/composer.json)
requires Common `^1.5.1`. The [Agent OS manifest](https://github.com/johnnickell/fight-agent-os/blob/61da6f0ca2c4b46e70745775e6b7b6225c6eb0d5/composer.json)
selects `0.11.*` / `1.5.*` at the inspected source, not proof of the final candidate's backend requirements.
John approved v0.11.0 / v1.5.1 as the audit target for this handoff and included the Symfony dependency update
in the eventual implementation scope. No dependency change is made or authorized now. The locked pair remains
baseline evidence.

## Existing WF-001 findings

- **F-01:** The [v0.8.0 schema](https://github.com/johnnickell/fight-access-control/blob/319738255e682d587642b67856039f882b9588d6/openapi/Components.php#L37-L42)
  matches the seven released delivery states. The obsolete `failed` and `confirmed` values are gone.
- **F-02:** The [v0.8.0 catalog](https://github.com/johnnickell/fight-access-control/blob/319738255e682d587642b67856039f882b9588d6/openapi/CredentialDeliveryComponents.php#L16-L93)
  covers reset delivery, status and due-work commands/queries/results, including worker-facing shapes. Schema
  inclusion does not make them public HTTP operations. The [drift tests](https://github.com/johnnickell/fight-access-control/blob/319738255e682d587642b67856039f882b9588d6/tests/OpenApi/CredentialDeliveryComponentsTest.php)
  check generated enum, lifecycle wire values, message/result shapes and references. The package owner's saved
  clean v0.8.0 certification for that exact commit reports 16 OpenAPI composition tests and 659 assertions passed.
  These were not rerun here; no Symfony OpenAPI composition is inferred.
- The [released changelog](https://github.com/johnnickell/fight-access-control/blob/6258682512e2c8d76a3fa655dd633167bd8f55b6/CHANGELOG.md)
  provides the inventory starting point: v0.5.0 adds Agent provisioning/delivery/profile/MCP, Features and grant
  expiry; v0.6.0 changes invitation retry; v0.7.0 adds activation origin and optional registration/recovery;
  v0.8.0 changes Role revisions, persisted reset authority and managed-policy reconciliation. Later changes
  include invitation handler changes (v0.9.0), typed system actors for role assignment (v0.10.0), delivery expiry
  persistence (v0.10.1), and admin session-revocation audit handling (v0.11.0). Verify the actual released
  portable Symfony permission admission contract, not just an Unreleased changelog entry. This inventory is
  not the full message/port/schema audit or a boundary classification.

## Approved release audit: v0.11.0 / v1.5.1

- Peeled upstream tags match Packagist source/dist references: AccessControl `6258682512e2c8d76a3fa655dd633167bd8f55b6`,
  Common `c73690164a9f112dbf14d774c56a7c01519b88aa`. In the GitHub release archives, five AccessControl files
  (manifest, schema bootstrap, main and delivery catalogs, Symfony permission subscriber) and the Common
  manifest match their tagged blobs byte for byte. This sampled the archives; it was not a Composer install.
  The AccessControl manifest declares PHP `>=8.5`, Common `^1.5.1` and PSR HTTP interfaces. Declared Common
  compatibility is verified, not Symfony platform resolution or boot.
- **F-01 and F-02 have evidence at the approved tag.** The [generated-schema regression source](https://github.com/johnnickell/fight-access-control/blob/6258682512e2c8d76a3fa655dd633167bd8f55b6/tests/OpenApi/CredentialDeliveryComponentsTest.php)
  checks all seven invitation and credential status values against the enum and serialized views, including
  activation origin. The [delivery catalog](https://github.com/johnnickell/fight-access-control/blob/6258682512e2c8d76a3fa655dd633167bd8f55b6/openapi/CredentialDeliveryComponents.php)
  retains the missing v0.4.0 shapes and adds explicit absent-status results, typed actor provenance, and a
  three-state due-work subset. Consume status through an authorized projection; due work, delivery and expiry
  remain worker/composition operations for this draft. These package components do not define Symfony routes.
  The owner’s clean tagged certification reports **220 OpenAPI tests / 5,160 assertions** and
  **10,273 package tests / 100,836 assertions** passing. Reused evidence, not rerun; no Symfony document was generated.
- **Symfony admission is available, not wired.** The tagged [Symfony subscriber guide](https://github.com/johnnickell/fight-access-control/blob/6258682512e2c8d76a3fa655dd633167bd8f55b6/docs/symfony-permission-admission.md)
  qualifies controlled HttpKernel composition, not this starter's FrameworkBundle, firewall or compiled
  routing. If selected in WF-006, prove trusted matching and request authority before the subscriber's
  priority 16; the default priority-8 firewall isn't the supplier. The release suggests HttpFoundation,
  HttpKernel and Routing `^8.1.11` for that integration; Symfony currently locks 8.1.9, 8.1.6 and 8.1.6,
  respectively. This is a compatibility check for that adapter choice, not a hard Composer requirement or
  authority to upgrade unrelated packages. WF-006 must settle the actual composition and denial contract.
- **Lists have public pagination input.** Tagged `ListUsers`, `ListRoles` and `ListPermissions` accept Common
  `Pagination` with integer bounds and a named ordering map. Symfony must still prove safe translation from the
  candidate's URL options and page/count agreement against persisted authorized data. This is not evidence of
  search, every sort key or an exact response envelope. The [tagged v0.11.0 release notes](https://github.com/johnnickell/fight-access-control/blob/6258682512e2c8d76a3fa655dd633167bd8f55b6/docs/release-0.11.0.md)
  also require the trimmed admin revocation reason in audit records when audit is enabled, with audit and
  revocation in one transaction. Do not expose it in self-service or the success event.

**Hold:** This checks the two historical schema findings at the target and identifies concrete constraints for the
human slice. It does not satisfy WF-001's full v0.4.0-to-v0.11.0 inventory and classification. Still trace the
public ports, messages, results, errors, transaction and authorization guarantees across the full delta (including
Agent delivery/rotation/MCP, Features, registration, managed policy, audit, and portable admission) and classify
HTTP, CLI, worker, composition-only and explicitly excluded capabilities. Reconcile the human rows below with that
inventory and the exact pack; Symfony OpenAPI composition remains unproved.

## Proposed mapping for the scoped handoff

These are consumer requirements observed in the [shared React guide](https://github.com/johnnickell/fight-agent-os/blob/61da6f0ca2c4b46e70745775e6b7b6225c6eb0d5/packages/react/README.md)
  and its typed services, not existing Symfony routes or proof of the final pack. Paths below are relative to
  `/api/v1`. At handoff, reconcile each row against the exact packed candidate, its wire response decoder,
  approved Symfony admission and the selected release's public commands, queries and ports.

| Journey | Candidate HTTP surface | Local contract or evidence still needed |
| --- | --- | --- |
| Login and continuity | `/auth/login`, `/auth/csrf`, `/auth/refresh`, `/auth/logout`, `/me` and public input schemas | WF-003/005/006: safe responses, single session owner, memory-only credentials, approved cookie/CSRF policy, current principal on protected requests; prove stale or revoked authority does not continue. |
| Activate, reset, change password | `/auth/activate`, `/auth/password-reset`, `/auth/password-reset/complete`, `/auth/password/change` | WF-004/005/007: persistent activation and reset authority, single-use and safe failure semantics, post-commit delivery to local capture and the session effect of password changes. |
| Invite and manage pending users | `/invitations`, `/invitations/{userId}` and supported delivery mutations; `/users/{userId}` | WF-004/006/007/008: invitation-led CLI admin bootstrap, distinct read versus mutation admission, eligibility, safe delivery status, retry and local capture. No public registration or HTTP first-admin route. |
| Self versus admin sessions | `/me/sessions` and `/users/{userId}/sessions`, with permitted revocation on each | WF-005/006/008: self ownership/current-session protection versus independent admin read/revoke permission and target/reason rules; safe session views and revocation observed by subsequent requests. |
| Admin users and role assignment | `/users`, `/users/{userId}`, permitted lifecycle and role mutations | WF-004/006/008: independent read/action/elevation authority, target lifecycle checks, managed-role fences and committed state; verify real Symfony denials and refetch. |
| Roles and Permissions | `/roles`, `/permissions`, detail reads and permitted custom Role/permission mutations | WF-004/006/008: separate catalog read permissions, authoritative Role revisions, managed/ineligible grant protection, read-only Permissions, safe persisted results and truthful conflict responses. |
| Three tables and host composition | Users/Roles/Permissions list options; public controls/account/styles exports | WF-008/009: bounded `page`, `per_page`, `sort`, `order`; whole authorized dataset ordered by allowed ID/Created fields with identity ties and matching totals. Prove copied links, reload and Back/Forward against real pages; no Access Control search or filters. Qualify host navigation, branding and a distinct host page using the exact packed bytes. |

For this slice, propose deferring Agent/HMAC, public registration, email change, broader scheduler/realtime
qualification, and other starters. Local captured mail still needs an accepted transaction and delivery contract;
deferring broader realtime does not waive it. WF-010 must explicitly accept the scoped requirements and exclusions.

## Frontend artifact evidence and supplier handoff

The accepted TASK-00128 implementation `05a5dbbda83296916c7104fc386c6c5922099fd3` is an ancestor of inspected
Agent OS `develop` at `7ed1972717c6d15174a21bfa648074874b34dec5`. That source declares `@fight/react@0.1.0` and
exports `./account`, `./controls`, and `./styles.css` in its [package manifest](https://github.com/johnnickell/fight-agent-os/blob/7ed1972717c6d15174a21bfa648074874b34dec5/packages/react/package.json).
The [Agent OS client manifest](https://github.com/johnnickell/fight-agent-os/blob/7ed1972717c6d15174a21bfa648074874b34dec5/client/package.json)
still selects `file:../packages/react` in normal development. That is not the same-artifact consumer proof.

An existing Agent OS pack report identifies `fight-react-0.1.0.tgz` with npm integrity
`sha512-Isi1Xy9GMnVnLsgsFZA3Qe5QgQtoql8ph10E5mp6gucwpglGTDvLJ51m2kacYpParjSdqoXzxAtnDbQaLlkRmg==`.
The report itself does not identify the originating Git source. The [pack-check script](https://github.com/johnnickell/fight-agent-os/blob/7ed1972717c6d15174a21bfa648074874b34dec5/client/scripts/qualify-package.mjs)
tests public imports in a temporary extracted sample consumer, records npm metadata, and deletes the temporary
archive. No matching retained tarball was found in the inspected Agent OS checkout. The report proves neither
that this is the selected post-TASK-00128 pack nor that either real host installed it.

**Required from the Agent OS TASK-00598 owner:** supply one retained tarball with exact packaging source commit
and lock/toolchain, archive SHA-256, and its public contract/exports. Provide a real Agent OS
install and journey result for those same bytes, not the sample consumer alone. Symfony must then check the
same bytes through the three public exports and map every supported journey against the exact decoder and
server response contract. No pack attempt or provider changes were made during planning.

## Next evidence

The full release delta stays open in WF-001; it no longer blocks [TASK-00009](../../tasks/archive/00009-TASK.md).
The [operation inventory](WF-001-v0.11.0-operation-inventory.md) accounts for the registered Commands and Queries.
The later TASK-00009 coordination record identifies the approved revised archive, superseding the missing artifact
in the initial inspection above. The scoped Symfony contracts are recorded in WF-010. Verify the selected archive
before receiving-project installation; neither this research nor the supplier's acceptance proves Symfony behavior.
