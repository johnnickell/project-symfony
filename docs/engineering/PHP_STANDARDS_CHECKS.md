# Check the Symfony PHP standards

Use this guide with the [engineering standards](STANDARDS.md) when implementing or reviewing an entry point.
Run the existing gate, then trace the changed entry from registration to its observable result. A green gate
proves only what its tools measure. Record the exact revision, commands, exits, counts, warnings and remaining
gaps in the task evidence; use **aligned**, **gap**, **scoped exception** or **unverified** for each inspected rule.

## Run the owning checks

From the selected checkout, follow [Build preparation](BUILD.md#preparation-and-isolation). On a fresh gate-only
checkout, copy `.env.example` to `.env` if absent and run `./bin/prepare --gate-only`. Do not share vendor files
or start the full account stack for the PHP gate. Run `./bin/planning-check` for planning and `./bin/build` for
the full gate. Use the focused commands below only for iteration, diagnosis or missing evidence; do not rerun
passing phases just to report them again.

| Rule | Command, inputs and expected result |
| --- | --- |
| Fight formatting | `./bin/exec php vendor/bin/phpcs` applies the installed Fight Common rules through [`phpcs.xml`](../../phpcs.xml): `src/` and `tests/`, excluding `tests/Fixture/` and runtime output; vendor code supplies the rules, not scan targets. Exit zero means no blocking diagnostics in that scope; nonzero reports violations or a tool failure. It is **not** a whole-repository pass. For an observable violation and control, use the read-only stdin probe below. |
| Dependency direction | `./bin/exec php vendor/bin/deptrac --fail-on-uncovered --report-uncovered --report-skipped` and `./bin/exec php vendor/bin/deptrac debug:unassigned --no-cache` use [`deptrac.php`](../../deptrac.php). The first must exit zero with no violations or uncovered dependencies and the second must list no unassigned owned classes. Inputs are class dependencies in `src/`, not configuration, tests, vendor source internals or free-function calls. Read the collectors and rules to check the package roles that are actually enforced; inspect namespace shape, helper imports and composition separately. |
| Unit-only coverage | Fresh application execution writes `var/reports/coverage/unit/clover.xml` from Unit only, with Xdebug, coverage metadata and unexecuted source included. Normal `./bin/build` always validates planning freshly. If it prints `Application gate reused: <receipt path>` and exits zero, cite that original receipt and its retained Clover; no suites ran and Clover was not rewritten. If it prints `Build cache miss: <reason>`, check the new run's result; a failed run does not qualify. Do not rerun a qualifying hit just to regenerate Clover. Use `./bin/build --force` when deliberately fresh application execution is needed. See [build cache evidence](LOCAL_TOOLING.md#two-caches-with-different-lifetimes). [`phpunit.xml.dist`](../../phpunit.xml.dist) includes `src/` excluding only `src/Adapter/Kernel.php`; config, scripts, vendor and generated output are outside that denominator. `./bin/coverage` checks the existing artifact without running tests. It requires exact equality of project covered/total statements and rejects production coverage-ignore directives and missing, malformed or contradictory evidence. For per-class review, inspect the Clover `file/class/metrics` covered/total statement counts (group by file and class); inspect executable `line` entries of type `stmt` for zero hits. These are Xdebug/PHPUnit's Clover measures, not separate line/branch gates. A zero-hit executable line, missing expected class data, or unconfirmed report provenance must be explained, not counted as a pass. |
| HTTP contract | Match the `Route` and `OpenApiOperation` attributes on the Action to its actual input checks and the Responder's `OpenApiResponse`. From the prepared [local account environment](LOCAL_ACCOUNT.md), `./bin/exec php scripts/account-openapi.php` should emit OpenAPI 3.1 JSON. The exporter combines Symfony routes, those declarations and released schemas. It rejects missing or unmatched declarations, inconsistent bearer metadata and mismatches between static `RequiresPermission` and `IsGranted` declarations. It does not exercise live admission, HTML or Console; verify actual responses separately. |

### Read-only formatter probe

From the prepared checkout root, send a copy of the Responder with only the `respond()` opening brace moved
onto its signature line, then send the original as a control. Python changes only the bytes sent to stdin;
`--stdin-path` tells PHPCS which file the input represents. Neither command modifies source or creates a fixture.

```bash
file=src/Adapter/Http/Responder/Api/AccountSessionListResponder.php
(
    set -o pipefail
    python3 - "$file" <<'PY' | ./bin/exec php vendor/bin/phpcs --stdin-path="$file" -
from pathlib import Path
import sys

source = Path(sys.argv[1]).read_bytes()
original = b"public function respond(ResultSet $sessions): JsonResponse\n    {"
if source.count(original) != 1:
    sys.exit("Expected one respond() signature and brace; inspect the current source before probing.")
sys.stdout.buffer.write(source.replace(original, original.split(b"\n")[0] + b" {", 1))
PY
)
```

Expect exit `1` with `Opening brace should be on a new line`. If the signature or brace no longer matches or
PHPCS reports another error, inspect the cause rather than counting any nonzero exit as proof. Run the control
in the same shell; expect exit `0` and no diagnostics. Confirm that Git status is unchanged from before the probe.

```bash
./bin/exec php vendor/bin/phpcs --stdin-path="$file" - < "$file"
git status --porcelain=v1
```

## Trace a representative entry

### An ordinary protected read: list sessions

- **Aligned — entry, injection and ownership.** [`ListAccountSessionsAction::handle()`](../../src/Adapter/Http/Action/Api/ListAccountSessionsAction.php)
  declares `account_own_sessions` and `account_other_sessions` for `GET /api/v1/me/sessions` and
  `GET /api/v1/users/{userId}/sessions`. [`config/routes.php`](../../config/routes.php) imports them only in `local`.
  [`config/account.php`](../../config/account.php) wires the capability with
  Symfony constructor injection. Read `handle()` and `pagination()`: they check transport, bind the current
  principal, validate target ID and bounded query input, then fetch `ListActiveSessions` once through the injected
  `QueryBus`. There is no create ID for a read. The package owns the query and session View; the
  [`AccountSessionListResponder::respond()`](../../src/Adapter/Http/Responder/Api/AccountSessionListResponder.php)
  method maps safe records and sets the cache policy without fetching missing data. See
  [`ProtectedSessionsTest`](../../tests/Unit/Adapter/Http/Account/ProtectedSessionsTest.php) for bounded output,
  distinct read permissions and rejected inputs. No separate MCP entry is in this slice.
- **Scoped exception — permission declaration.** The Action uses Symfony `IsGranted` and its permission voter,
  not literal `RequiresPermission`. The selected permission differs for self-service and administrative reads;
  the Action checks it before fetching. Follow the firewall wiring in
  [`config/packages/local/security.php`](../../config/packages/local/security.php) and the Action's
  `ProtectedAccountAccess` collaborator. Preserve both the framework declaration and live authority checks;
  swapping in an attribute without an enforcing listener is not a migration.
- **Aligned — OpenAPI location.** The Action declares bearer and query metadata for each route. The Responder
  declares its `SessionPage` envelope and supported outcomes. Static permission declarations on other Actions
  use `RequiresPermission` for exporter-checked intent and retain Symfony `IsGranted` for runtime enforcement.
  Do not stack static permissions on the session Action: its two routes select different permissions at runtime.
- **Gap — Fight Common input attributes.** The installed Symfony `Validation` listener reads the query or
  form bag at `kernel.controller`, before the Action's checks and before Symfony's `IsGranted` listener. It does
  not consume the provider's explicit source attributes or the admitted raw account JSON. The account input
  code retains its own source and order. Do not add attributes that validate a different input or run too early.

### First administrator: a confirmed local console exception

- **Aligned — explicit admission and injection.** [`scripts/console.php`](../../scripts/console.php) uses the bare
  Kernel; [`Kernel.php`](../../src/Adapter/Kernel.php) imports `config/account.php` only for `local`.
  [`BootstrapFirstAdminCommand`](../../src/Adapter/Console/Account/BootstrapFirstAdminCommand.php) registers
  `app:account:bootstrap`, injects `FirstAdmin` and the configured address path, requires `--confirm` and validates
  the bounded file as an `EmailAddress`. The caller boundary is the trusted local operator, not an authenticated
  HTTP user; confirmation is not authentication. No HTTP route or OpenAPI operation is expected.
- **Scoped exception — more than one dispatch.** [`FirstAdmin::invite()`](../../src/Application/Account/FirstAdmin.php)
  coordinates distinct committed steps, not one ordinary create. [`DbalFirstAdminProgress::reserve()`](../../src/Adapter/Persistence/Account/DbalFirstAdminProgress.php)
  fences and persists the typed `UserId` and message IDs before dispatch (or reloads the reservation). `FirstAdmin`
  passes that same `UserId` into `InvitePendingUser` and verifies persisted invitation and audit evidence before
  conditionally dispatching `AssignRoleToUser`. Both commands use the injected configured `CommandBus`; neither
  calls a handler directly. Completion checks the assignment and its audit evidence. Reruns reconcile the same
  reservation rather than repeat completed steps. Package delivery is separate. Inspect
  [`FirstAdminTest`](../../tests/Unit/Adapter/Account/FirstAdminTest.php) and
  [`DbalFirstAdminProgressTest`](../../tests/Unit/Adapter/Persistence/Account/DbalFirstAdminProgressTest.php)
  for admission, correlation and resume behavior. Keep typed ID allocation under the reservation fence.
- **Aligned in this slice — inward dependencies.** `FirstAdmin` coordinates through injected ports and public
  package types. The persistence adapter depends on its inward `FirstAdminProgress` contract, not the reverse.
  The package owns User, typed identity, repository and messages; this slice does not add a shadow `src/Domain`
  aggregate. Review package dependency direction in the local Deptrac rules, not by copying package internals.

### Preserve sign-in and the web/console split

Follow the `account_login` POST route to [`LoginAction::handle()`](../../src/Adapter/Http/Action/Api/LoginAction.php)
and [`SessionResponder::respond()`](../../src/Adapter/Http/Responder/Api/SessionResponder.php). Sign-in uses the package's
public `UserAuthentication` capability after the Action's cookie and input admission, not an invented command
or a bearer permission the caller cannot yet have. [`AccountSessionActionsTest`](../../tests/Unit/Adapter/Http/Account/AccountSessionActionsTest.php)
checks the committed session response; the gate does not prove a live browser sign-in. Do not move account JSON
into the eager common decoder: [`public/index.php`](../../public/index.php) wraps the Kernel with the account web
boundary, while Console stays bare. The existing Functional suite retains the non-account JSON and HTML journeys.

## Remaining migration work

- **Gap — formatter scope and actual drift.** The gate omits maintained PHP in `config/`, `public/`, `scripts/`,
  `database/migrations/`, root PHP tool configuration and `tests/Fixture/`. Diagnose outside the default target
  with this tracked-file scan from the checkout root. It includes nested PHP files under the named directories
  and excludes generated `config/reference.php`, untracked files, fixtures and vendor code.

  ```bash
  (
      set -o pipefail
      git ls-files -z -- 'config/*.php' 'public/*.php' 'scripts/*.php' 'database/migrations/*.php' \
          deptrac.php rector.php ':(exclude)config/reference.php' |
          xargs -0 ./bin/exec php vendor/bin/phpcs --report=summary
  )
  ```

  Expect a nonzero exit with the current drift; read the PHPCS summary to distinguish diagnostics from a tool
  failure. This scan does not change the default gate. For example, `config/routes.php`, `config/common/messenger.php`
  and `scripts/account-openapi-contract.php` report diagnostics. Qualify maintained fixtures separately before
  changing their exclusion. Align files in bounded batches
  before expanding the existing gate; do not reformat generated/vendor files or change Symfony route, configuration
  or migration semantics. Core tooling logic already uses PHP; shell entry wrappers retain Docker/host invocation
  semantics. Review any remaining non-PHP scripts for practicality when changing them, not by blanket conversion.
- **Gap — Application layout and value shape.** `src/Application/Account/FirstAdmin.php` groups by context but has
  no responsibility/aggregate namespace. [`FirstAdminReservation`](../../src/Application/Account/FirstAdminReservation.php)
  is readonly but exposes public properties rather than getters. If migrated, inventory consumers first, including
  `config/account.php`, `DbalFirstAdminProgress` and the bootstrap tests; retain compatibility for any downstream
  use and preserve reservation and audit identity. The sampled Action and orchestration use explicit private readonly
  collaborators and Fight types; the Symfony configurator helpers in `config/account.php` use `use function`.
  A repo-wide SOLID, naming and helper-usage audit is **unverified**. Deptrac's current Fight Adapter collector
  covers Common, not AccessControl Adapter; it is not proof of that additional dependency allowance.
- **Gap — test paths and enforcement granularity.** `tests/Unit/Adapter/Account/FirstAdminTest.php` combines the
  Console and Application cases instead of mirroring both source paths, and `ProtectedSessionsTest.php` groups
  several HTTP classes. Align paths when touching these boundaries without splitting cohesive scenarios or dropping
  assertions. Compare expanded Unit/Integration/Functional counts against the [suite balance guide](STANDARDS.md#test-quality-and-suite-balance),
  not a quota. The gate checks project statements, not a separately enforced per-class executable-line metric;
  review the Unit Clover detail without weakening the gate or claiming branch coverage.
