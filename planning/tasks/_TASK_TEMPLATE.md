---
id: TASK-NNNNN
ticket: TICKET-NNNNN
kind: feature
title: Brief executable outcome
status: needs-triage
order:
blocked_by:
pr:
authorized: no
review: pending
review_evidence:
verification:
---

# Brief executable outcome

## Outcome

Describe one independently reviewable outcome, normally one PR. Link the accepted requirement and EPIC; only
small standalone bugs/chores may omit the parent. Follow [CONVENTIONS.md](../CONVENTIONS.md). Before verified cutover,
only TASK-00001 may execute under the explicit bootstrap exception; template availability is not authority.
When scope is accepted, set `status: ready-for-agent` without choosing an implementation checkout or granting
execution authority.

## Scope

- In scope: owned boundaries, package assumptions, documentation, and precise supersession.
- Out of scope: name the excluded action and its object, such as releasing the starter package. An explicit
  Build includes a ready PR after independent acceptance. Record a local-only limit when the maintainer sets one.

## Use cases and contracts

| Use case | Commands | Queries | Events | Expected side effects |
| --- | --- | --- | --- | --- |
| Describe the interaction | Name or justified N/A | Name or justified N/A | Name or justified N/A | Describe effects |

## Validation and permissions

Describe success, rejection/failure, validation, permissions, and security boundaries. Justify non-applicability.
Requirement approval is not execution authority; record the explicit authorization before setting `authorized: yes`.

## Acceptance criteria

- [ ] Observable outcome and applicable failure paths, mapped to parent requirements.

## Verification and evidence

Use [execution](../../docs/engineering/EXECUTION.md), [review](../../docs/engineering/REVIEW.md),
[QA](../../docs/engineering/QA.md) and [handoffs](../../docs/engineering/HANDOFFS.md). Keep detailed results in
ignored task runs and canonical independent reports, not appended tracked acceptance narratives.
Name focused Work checks, before/after evidence, and `./bin/build`. For independent QA, specify the setup,
interface, action, expected result, rejection cases and evidence to collect. Name prerequisite owners without
assigning testing, captures or sign-off on observations to a person. For a bug, reproduce it with a failing
regression before repair unless technically impossible with a recorded reason. Verify tools/documents directly, without
tooling tests or invalid fixtures. Record actual counts, warnings, limitations, and evidence references.

## Coordination

Name dependencies during planning. Record the selected checkout/worktree, feature branch/base, and explicit
execution authority during Work or Build setup, before implementation. Keep SUBTASK coordination under ignored
`.runs/tasks/<TASK-ID>/runs/<run-id>/`; the TASK retains the complete outcome.

## Completion notes

Keep status truthful; implementation/verification and independent acceptance are distinct. Canonical ignored
reports identify the exact snapshot under the shared evidence contract. A material contributor cannot independently accept the TASK. Use `ready-for-human` while awaiting review;
`done` requires accepted review and verification references. Record findings, disposition, and risks. Publication,
merge, hosted checks, release, deployment, and archive authority are separate. Refresh generated views after edits.
