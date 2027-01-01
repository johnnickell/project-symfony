---
id: TICKET-00014
epic: EPIC-00003
title: Run the shared account and administration UI against Symfony
status: done
approved: yes
blocked_by:
---

# Run the shared account and administration UI against Symfony

## Outcome

Under [EPIC-00003](../../epics/archive/00003-EPIC.md), both real hosts use the same retained frontend archive through public
exports. Symfony supplies the HTTP, session, permission, persistence and local mail behavior and uses its own
branding and host page.

## Use cases and contracts

A human can sign in, activate, reset and change a password and manage their sessions. An admitted administrator
can handle invitations and users and operate eligible custom roles and grants, with a read-only permission
catalog. Protected reads, mutations and session actions enforce current authority on the server. A developer
can set up the host locally, capture mail, navigate the three paged lists and add a host-owned page.

## Scope and exclusions

The approved dependency evidence gate is limited to the released contracts this slice uses. The broader WF-001
release audit stays open and does not block this slice. No Access Control search, real mail enrollment, package
publication, production deployment, Agent/HMAC, email change or broader starter rollout.

## Acceptance criteria

- [ ] Both hosts prove use of the same retained archive and public runtime, type and style exports.
- [ ] Real journeys and direct denial checks prove the accepted Symfony API, session/CSRF, transaction, audit,
  local mail, pagination/totals and URL/history contracts. Distinct branding and host page work.
- [ ] Focused Symfony checks and the normal `./bin/build` pass; Composer resolution alone is not integration proof.

## Dependencies and verification

Agent OS TASK-00598 supplies the retained archive, source commit, SHA-256 and real-host evidence. Symfony's
[scoped handoff](../../wayfinder/tickets/WF-010-implementation-handoff-acceptance-contract.md#proposed-symfony-task-qualify-the-shared-frontend-candidate)
records the local contracts. This requirement does not itself authorize execution.

## Implementation TASKs

<!-- planning:children -->
| Order | Record | Parent | Status | Blockers / gates | PR |
| --- | --- | --- | --- | --- | --- |
| — | [TASK-00009 — Integrate the packed shared account frontend with Symfony](../../tasks/archive/00009-TASK.md) | [TICKET-00014 — Run the shared account and administration UI against Symfony](00014-TICKET.md) | done | — | https://github.com/johnnickell/project-symfony/pull/40 |
<!-- /planning:children -->

## Progress and closeout

John approved this requirement; the scoped contract handoff is recorded. TASK-00009 owns execution and verification.
