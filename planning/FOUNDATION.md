# Foundation and capability inventory

Fight Symfony Starter is a public-source, Symfony-native application foundation. It composes public Fight Common
and Fight AccessControl contracts without becoming their implementation home. Source visibility does not imply a
release, Packagist publication, template enablement or create-project distribution.

| Boundary | Current implementation | Remaining scope |
| --- | --- | --- |
| Composition | `src/Adapter/Kernel.php`, `config/services.php`, ownership modules in `config/common/`, `config/access/` and `config/application/` | New bindings require the installed public contract and accepted use case |
| HTTP | Twig workspace and host-owned navigation with the published shared React account UI; explicit web JSON boundary; Symfony-owned human account and administration API composed in every environment | [TASK-00009](tasks/00009-TASK.md) is a local slice, with no production rollout |
| Console | Bare Kernel through `scripts/console.php` and `bin/console`; atomic local Super Admin bootstrap and exact invitation recovery, bounded local delivery command and opt-in Symfony Scheduler worker | No HTTP bootstrap or external mail |
| Account persistence | PostgreSQL account connection and migrations for users, sessions, grants, catalog, restricted audit and permanent bootstrap evidence; checkout-only Mailpit | [Scoped local setup](../docs/engineering/LOCAL_ACCOUNT.md); no public audit route |
| Dependencies | Released Common v2.0.0 and AccessControl v0.13.0 through Composer; `@fight-systems/react-foundation@0.4.0` through public exports | [WF-001](wayfinder/tickets/WF-001-released-package-contract-audit.md) closed with the wider boundary approved; the account slice retains its own scope |
| Verification | Prepared Compose `api` gate with named PHP phases, host planning, durable exact Unit coverage and retained Integration/Functional suites | TASK-00006 is independently accepted with applicable QA passed and published for human review/merge as [PR #23](https://github.com/johnnickell/project-symfony/pull/23) |
| Planning | Active EPIC → TICKET → TASK lifecycle with preserved legacy records | A future replacement for tracked planning is not implemented |
| Shared skills | External provider resources with local [project context](../docs/engineering/PROJECT_CONTEXT.md) | Installation and actual runtime qualification remain operator-owned |

[Architecture](../ARCHITECTURE.md) owns boundaries. The [Board](tickets/BOARD.md) owns executable priority,
[Roadmap](ROADMAP.md) owns strategy, and [Wayfinder](wayfinder/README.md) owns unresolved decisions.
The original Hello World shell and Common v1.4.0 / AccessControl v0.8.0 pair are historical baselines.
[Board reconciliation](tickets/BOARD.md#now) records PR #23 merged, with no remaining merge action.
Historical receipts are not fresh proof. Local account capability is not independent acceptance, a release,
or production readiness.
