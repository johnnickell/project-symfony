---
id: TICKET-00020
epic: EPIC-00005
title: Refresh account views through private Mercure events
status: ready-for-agent
approved: yes
blocked_by: TICKET-00016
---

# Refresh account views through private Mercure events

## Outcome

Authorized users see committed account catalog and membership changes in the existing UI after background refetch. Follow the [WF-007 allowlist and topic rules](../wayfinder/tickets/WF-007-async-scheduling-realtime-contract.md#resolution) and the [WF-008 token and stream contract](../wayfinder/tickets/WF-008-complete-http-operation-matrix.md#accepted-subscription-token-issuance).

## Use cases and contracts

- Access JWT issuance and refresh include the separately signed subscriber JWT in `rtt` only for topics the current principal may read. The inner and outer tokens have the same expiry and separate signing keys. Combined membership topics require both catalog read permissions. A topic grant is not API read authority.
- The browser opens a same-origin fetch-based SSE stream with only the inner token in the Authorization header. Replace it on successful refresh and stop on sign-out or loss of a valid grant. Refetch authorized state when a change arrives or the stream reconnects; do not require replay for correctness.
- Publish only allowlisted existing domain events after commit, with canonical dot-separated names and the full approved payload, never the outer bus envelope. No new event type, credentials, delivery feed or Agent topic. No Permission-definition publication in this scope.

## Scope and exclusions

Qualify the separate hub stream and existing UI integration. No extra account endpoint, login response field outside the access JWT, public topic, record mutation from the stream, or generic event feed. Verify bounds before enabling publication.

## Acceptance criteria

- [ ] Valid `rtt` allows only authorized topics; absent or invalid authority, the outer API JWT, and expired subscriber tokens do not gain access. Renewal reevaluates current permissions.
- [ ] The actual hub ends already-open access at token expiry. If this cannot be shown, payload publication remains disabled. Otherwise only approved event/audience pairs are visible, and rejected or rolled-back changes produce no catalog event.
- [ ] A representative change refreshes an open authorized catalog or membership view. The client reconnects on replacement without leaking tokens, and refetch on reconnect recovers from missed signals.

## Dependencies and verification

Use the isolated runtime and hub foundation in [TICKET-00016](00016-TICKET.md). End-to-end evidence needs `rtt` issuance and renewal plus a configured hub. Hub and frontend work can proceed independently of the complete firewall migration and scheduled mail. Use the EPIC's assembled walkthrough for the final cross-boundary check.

## Implementation TASKs

<!-- planning:children -->
| Order | Record | Parent | Status | Blockers / gates | PR |
| --- | --- | --- | --- | --- | --- |
| 20 | [TASK-00020 — Qualify private Mercure subscriptions before publishing account data](../tasks/00020-TASK.md) | [TICKET-00020 — Refresh account views through private Mercure events](00020-TICKET.md) | ready-for-agent | —; execution authorization missing | — |
| 21 | [TASK-00021 — Publish approved account events and refresh authorized views](../tasks/00021-TASK.md) | [TICKET-00020 — Refresh account views through private Mercure events](00020-TICKET.md) | needs-info | [TASK-00020 — Qualify private Mercure subscriptions before publishing account data](../tasks/00020-TASK.md); execution authorization missing; unfinished TASK-00020 | — |
<!-- /planning:children -->

## Progress and closeout

John approved the two-TASK split. [TASK-00020](../tasks/00020-TASK.md) can still qualify private subscriptions with account publication disabled once authorized. [TASK-00021](../tasks/00021-TASK.md) remains on hold for bootstrap cutover and supplier evidence for real account publication, in addition to verified hub expiry. Neither TASK is authorized for execution here.
