---
id: TICKET-00015
epic: EPIC-00004
title: Adopt standard Symfony setup and safe local web diagnostics
status: ready-for-agent
approved: yes
blocked_by:
---

# Adopt standard Symfony setup and safe local web diagnostics

## Outcome

Deliver the developer setup approved in [EPIC-00004](../epics/00004-EPIC.md): Symfony Flex recipes, familiar web
and console environment loading, checkout-local account setup, and the Symfony Web Debug Toolbar in local
`dev`. Keep Symfony in charge of setup; Fight Common and Fight AccessControl remain Composer integrations,
and Fight Agent OS remains external development tooling. Use the Fight `client/` convention for the React app.

## Use cases and contracts

| Use case | Expected result |
| --- | --- |
| Set up a clean checkout | Copy `.env.example` to `.env` before the first Symfony boot. Install locked dependencies and use web and console without needing `.env.local`. |
| Override local settings | Add an optional `.env.local` in the selected checkout. Symfony loads it in local development using its standard precedence; Compose's separate inputs and precedence are documented. |
| Deliver synthetic account mail | Run the manual worker using the selected checkout's verified HTTPS origin without entering the same value twice. Invalid or mismatched origins do not dispatch delivery. |
| Debug the local web app | Open the toolbar and profiler from the HTML homepage without exposing private account request or response data. |
| Build or edit the frontend | Find the React sources, npm manifests, and frontend tooling in `client/`. The build still serves the same app at the same URLs. |

No new domain commands, queries, events, or permissions are required. Existing account admission and the
web JSON middleware/bare-Kernel console split remain in force.

## Scope and exclusions

Use Symfony Flex, Dotenv, and relevant official recipes for the existing application. Use the official Symfony
web-app setup as a reference, not a mandate to install unrelated packages. Keep the existing Fight boundaries,
account and API behavior, and canonical verification. Do not reopen [TASK-00009](../tasks/00009-TASK.md), change
upstream packages, redo T-00012 test alignment, or authorize template publication, release, or deployment.
The frontend move is separate from the Flex work; it changes source and tooling paths, not frontend behavior
or dependencies.

## Acceptance criteria

- [ ] A clean locked install uses the relevant official recipes and tracks `symfony.lock`. Recipe changes preserve
  existing application behavior and keep required setup values in the tracked example.
- [ ] Track a secret-free `.env.example`; ignore `.env` and `.env.local`. Document a first-run copy that does not
  overwrite an existing `.env` and seed `.env` explicitly in CI before Symfony boot. Verify web and console with
  the copied `.env`, both with and without `.env.local`. Missing `.env` has a documented recovery step, not an
  implicit load of `.env.example`.
- [ ] Explain which settings Symfony and Compose read, including the account database host, name, user, and password
  file. Any supported non-secret database overrides agree across the two readers. Neither dotenv file contains
  secrets; database passwords and keys remain in private ignored files under `var/account/`. Existing database
  volumes are not reinitialized by configuration changes.
- [ ] Verify two checkouts with distinct local overrides and HTTPS hosts. Neither checkout affects the other's
  settings, runtime identity, database resources, or private Mailpit capture. Show one synthetic delivery using
  the selected checkout's verified origin. Preserve native TLS, exact origin and forwarded-header checks, and
  the manual bounded worker. Missing, invalid, or mismatched origins do not fall back to a different listener.
- [ ] Install the Web Profiler Bundle as a development dependency through Flex. The toolbar appears on the local
  HTML homepage and opens the profiler in `dev`. Production has neither the toolbar nor profiler routes. Account
  API responses stay unchanged, and profiling does not collect private account request or response data.
- [ ] Move the existing React workspace from `assets/` to `client/`. Update build commands, documentation, ignore
  rules, and any tooling that refers to the old source path. Verify that the retained frontend pack and locked npm
  build still work, `public/dist/` output and browser URLs are unchanged, and frontend dependencies remain ignored
  and checkout-local.

## Dependencies and verification

No prerequisite TICKET is identified. Establish Flex and environment loading before verifying the worker and
profiler against that setup. Use focused checkout, HTTP, and console checks and the normal `./bin/build` gate;
preserve exact Unit coverage and hosted checks. Record verification and independent acceptance on the authorized
implementation work. Requirement approval grants neither execution nor publication authority.

## Implementation TASKs

<!-- planning:children -->
| Order | Record | Parent | Status | Blockers / gates | PR |
| --- | --- | --- | --- | --- | --- |
| 10 | [TASK-00010 — Adopt Symfony Flex and safe local web diagnostics](../tasks/00010-TASK.md) | [TICKET-00015 — Adopt standard Symfony setup and safe local web diagnostics](00015-TICKET.md) | done | — | https://github.com/johnnickell/project-symfony/pull/49 |
| 11 | [TASK-00011 — Move the React workspace to client/](../tasks/00011-TASK.md) | [TICKET-00015 — Adopt standard Symfony setup and safe local web diagnostics](00015-TICKET.md) | ready-for-agent | —; execution authorization missing | — |
<!-- /planning:children -->

## Progress and closeout

John approved the complete two-TASK split: [TASK-00010](../tasks/00010-TASK.md) for Flex and local diagnostics,
then [TASK-00011](../tasks/00011-TASK.md) for the independent `client/` move. TASK-00010 is complete. TASK-00011 remains separately scoped and awaits execution authority.
