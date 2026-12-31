# Check the Symfony PHP standards

Use this guide with the [engineering standards](STANDARDS.md) when implementing or reviewing an entry point.
Run the existing gate, then trace the changed entry from registration to its observable result. A green gate
proves only what its tools measure. Record the exact revision, commands, exits, counts, warnings and remaining
gaps in the task evidence; use **aligned**, **gap**, **scoped exception** or **unverified** for each inspected rule.

## Run the owning checks

For the full lane, follow [Build preparation](BUILD.md#preparation-and-isolation) for your selected checkout.
A bound TASK uses managed startup; only standalone and hosted work use the gate-only recipe. Run `./bin/build`
from the selected checkout. Use the focused commands below only for iteration, diagnosis or missing evidence;
do not rerun passing phases just to report them again.

| Rule | Command, inputs and expected result |
| --- | --- |
| Fight formatting | `./bin/exec php vendor/bin/phpcs` applies the installed Fight Common rules through [`phpcs.xml`](../../phpcs.xml): `src/` and `tests/`, excluding `tests/Fixture/` and runtime output; vendor code supplies the rules, not scan targets. Exit zero means no blocking diagnostics in that scope; nonzero reports violations or a tool failure. It is **not** a whole-repository pass. For an observable violation and control, use the read-only stdin probe below. |
| Dependency direction | `./bin/exec php vendor/bin/deptrac --fail-on-uncovered --report-uncovered --report-skipped` and `./bin/exec php vendor/bin/deptrac debug:unassigned --no-cache` use [`deptrac.php`](../../deptrac.php). The first must exit zero with no violations or uncovered dependencies and the second must list no unassigned owned classes. Inputs are class dependencies in `src/`, not configuration, tests, vendor source internals or free-function calls. Read the collectors and rules to check the package roles that are actually enforced; inspect namespace shape, helper imports and composition separately. |
| Unit-only coverage | Every full `./bin/build` writes a fresh `var/reports/coverage/unit/clover.xml` from Unit only, with Xdebug, coverage metadata and unexecuted source included. A planning-only run does not generate coverage. Record the lane and use the report from the successful full run; a report left behind by an earlier or failed run is not proof. [`phpunit.xml.dist`](../../phpunit.xml.dist) includes `src/` excluding only `src/Adapter/Kernel.php`; config, scripts, vendor and generated output are outside that denominator. `./bin/coverage` checks the existing artifact without running tests. It requires exact equality of project covered/total statements and rejects production coverage-ignore directives and missing, malformed or contradictory evidence. For per-class review, inspect the Clover `file/class/metrics` covered/total statement counts (group by file and class); inspect executable `line` entries of type `stmt` for zero hits. These are Xdebug/PHPUnit's Clover measures, not separate line/branch gates. A zero-hit executable line, missing expected class data, or unconfirmed report provenance must be explained, not counted as a pass. |
| HTTP contract | Match the `Route` and `OpenApiOperation` attributes on the Action to its actual input checks and the Responder's `OpenApiResponse`. From the prepared [local account environment](LOCAL_ACCOUNT.md), `./bin/exec php scripts/account-openapi.php` should emit OpenAPI 3.1 JSON. The exporter combines Symfony routes, those declarations and released schemas. It rejects missing or unmatched declarations and inconsistent bearer metadata. Summaries with `%permissions%` use the owning Action's enforced `IsGranted` attributes. It does not exercise live admission, HTML or Console; verify actual responses separately. |

### Read-only formatter probe

From the prepared checkout root, send a copy of the Responder with only the `respond()` opening brace moved
onto its signature line, then send the original as a control. The first PHP command changes only the bytes sent
to stdin; `--stdin-path` tells PHPCS which file they represent. Neither command modifies source.

```bash
file=src/Adapter/Http/Responder/Api/V1/Sessions/ListSessionsResponder.php
(
    set -o pipefail
    ./bin/exec --portable-php -r '
        $source = file_get_contents($argv[1]);
        $signature = "public function respond(ResultSet|Throwable \$sessions): JsonResponse";
        $original = $signature."\n    {";
        if ($source === false || substr_count($source, $original) !== 1) {
            fwrite(STDERR, "Expected one respond() signature and brace; inspect the source before probing.\n");
            exit(1);
        }
        echo str_replace($original, $signature." {", $source);
    ' -- "$file" | ./bin/exec php vendor/bin/phpcs --stdin-path="$file" -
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

- **Aligned — entry, injection and ownership.** [`ListOwnSessionsAction`](../../src/Adapter/Http/Action/Api/V1/Me/Sessions/ListOwnSessionsAction.php)
  owns `GET /api/v1/me/sessions`; [`ListUserSessionsAction`](../../src/Adapter/Http/Action/Api/V1/Users/Sessions/ListUserSessionsAction.php)
  owns `GET /api/v1/users/{userId}/sessions`. Symfony imports them in every environment. The firewall checks transport
  and resolves the principal. The Actions validate the target and bounded query input and dispatch one package query. They share a
  Responder for the matched response contract. See [`ProtectedSessionsTest`](../../tests/Unit/Adapter/Http/Account/ProtectedSessionsTest.php).
- **Aligned — permission and export.** Each Action declares the exact `IsGranted` permission. The private export
  reads those attributes. The Action uses the admitted principal and checks applicable target scope before
  dispatch. The Responder documents the safe `SessionPage` envelope and supported outcomes.
- **Scoped input validation.** Account Actions declare body rules with Fight Common's `#[Validation]`.
  Common decodes and validates ordinary JSON after Symfony checks the request. The host retains transport,
  raw query and credential admission. Common rejects nested JSON values with a generic 400. Scalar rule failures
  on named forms can still return safe field messages. On rejected logins with password-only feedback, the host
  re-reads the bounded input with Common's decoder to keep noncanonical email failures private. Validation runs once.

### First administrator: confirmed local Console

- **Aligned — explicit admission and injection.** [The Console](../../scripts/console.php) uses the bare
  [Kernel](../../src/Adapter/Kernel.php). [BootstrapSuperAdminCommand](../../src/Adapter/Console/Account/BootstrapSuperAdminCommand.php)
  registers `access:bootstrap:admin`, checks the local runtime and explicit confirmation, and validates
  the address argument. It shows the User ID before it dispatches the shared command synchronously.
- **Aligned — one owning transaction.** [DbalBootstrapEvidenceRepository](../../src/Adapter/Persistence/Repository/Access/DbalBootstrapEvidenceRepository.php)
  uses the account catalog fence, requires fresh-installation evidence and retains the permanent record on
  Doctrine's transaction. The package owns the eligibility decision and atomic account operation. A separate local
  [invitation command](../../src/Adapter/Console/Account/BootstrapInvitationCommand.php) inspects the same
  User ID and requires the current delivery ID for recovery. Existing delivery handles committed work.

### Preserve sign-in and the web/console split

Follow the `account_login` POST route to [`LoginAction::handle()`](../../src/Adapter/Http/Action/Api/V1/Auth/LoginAction.php)
and [`LoginResponder::respond()`](../../src/Adapter/Http/Responder/Api/V1/Auth/LoginResponder.php). Sign-in uses the package's
public `UserAuthentication` capability after the host's cookie and input admission, not an invented command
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
- **Unverified — project-wide design review.** Deptrac's current Fight Adapter collector covers Common.
  Inspect other dependency boundaries, naming and helper use separately where they are touched.
- **Gap — test paths and enforcement granularity.** `ProtectedSessionsTest.php` groups
  several HTTP classes. Align paths when touching these boundaries without splitting cohesive scenarios or dropping
  assertions. Compare expanded Unit/Integration/Functional counts against the [suite balance guide](STANDARDS.md#test-quality-and-suite-balance),
  not a quota. The gate checks project statements, not a separately enforced per-class executable-line metric;
  review the Unit Clover detail without weakening the gate or claiming branch coverage.
