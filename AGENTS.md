# Fight Symfony Starter

[Architecture](ARCHITECTURE.md) · [Standards](docs/engineering/STANDARDS.md) · [Project context](docs/engineering/PROJECT_CONTEXT.md) · [Build](docs/engineering/BUILD.md) · [Local tooling](docs/engineering/LOCAL_TOOLING.md) · [PHP](docs/engineering/PHP_STANDARDS_CHECKS.md)

## Work routing

For “what’s next?”, follow [work routing](planning/CONVENTIONS.md#lightweight-work-routing).
Edit the owning EPIC, TICKET or TASK and regenerate the [Board](planning/tasks/BOARD.md)
with `./bin/planning-check --write`. Verify with `./bin/planning-check`.

## Delivery

- Read the assigned TASK and its parents. Use the selected worktree and its managed runtime.
  Preserve unrelated work and main data. Keep private evidence in ignored `.runs/`.
- Use public Common and AccessControl APIs through Composer. Keep business rules in the packages
  and framework wiring in the starter.
- Use `handle()` for Actions and `respond()` for Responders. Keep web JSON middleware out of Console.
- Prefer clear code. Document only decisions, constraints or operator steps the code cannot explain.
- Run `./bin/build` before commit and PR. Only a verified planning-only comparison can skip
  application checks. Report what ran. Add checks only for risks existing coverage misses.
- Use disposable fixtures for independent QA. Keep the workstation ingress installation unchanged.
  Submit accepted work to `develop`. Preserve the remote branch for human merge.
