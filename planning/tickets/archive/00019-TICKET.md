---
id: TICKET-00019
epic: EPIC-00005
title: Recover pending account email on a schedule
status: done
approved: yes
blocked_by:
---

# Recover pending account email on a schedule

## Outcome

Recover already committed invitation and password-reset email work through the same bounded path as the manual CLI worker. Follow the approved [WF-007 scheduling contract](../../wayfinder/tickets/WF-007-async-scheduling-realtime-contract.md#accepted-scheduling-baseline).

## Use cases and contracts

- Symfony Scheduler requests one bounded scan each minute, skipping overlapping work. After downtime scan eligible records, not missed ticks. A skipped tick never discards stored work.
- Use AccessControl discovery, claim, delivery, retry and expiry contracts through configured buses. The provider acts outside the transaction and the package records the outcome separately. Keep the manual CLI and checkout-local Mailpit. CLI and scheduler use admitted local worker authority, not a browser identity.
- Inspect persisted state after a failure. Logging distinguishes failed or stalled scanning from provider outcomes without exposing credentials or inferring delivery. Re-entry does not reissue accounts or promise exactly-once mail.

## Scope and exclusions

Document readiness, operator recovery and safe shutdown for this lane. No HTTP job endpoint, public status feed, external mail, second outbox, Redis wake-ups or Mercure credential events.

## Acceptance criteria

- [ ] An eligible committed invitation or reset is found by scheduled work and reaches local capture. Denied, uncommitted or obsolete work is not sent by the scan.
- [ ] Competing or skipped ticks do not overlap. Restart after interruption discovers eligible persisted work without replaying ticks or creating new invitation authority.
- [ ] Operators can run the bounded CLI and identify a failed or stale scheduler without reading secrets. Preserve package claim and retry behavior without duplicating the existing manual delivery suite.

## Dependencies and verification

The committed-work and Mailpit lane already exists. Qualify the scheduled path against checkout-owned storage and mail; no Mercure or firewall dependency. Verify the assembled persistence and runtime together at EPIC acceptance without repeating unchanged evidence.

## Implementation TASKs

<!-- planning:children -->
| Order | Record | Parent | Status | Blockers / gates | PR |
| --- | --- | --- | --- | --- | --- |
| 19 | [TASK-00019 — Recover pending account email with Symfony Scheduler](../../tasks/archive/00019-TASK.md) | [TICKET-00019 — Recover pending account email on a schedule](00019-TICKET.md) | done | — | https://github.com/johnnickell/project-symfony/pull/63 |
<!-- /planning:children -->

## Progress and closeout

John approved the complete one-TASK plan in [TASK-00019](../../tasks/archive/00019-TASK.md). The TASK records execution
authorization and checkout selection.
