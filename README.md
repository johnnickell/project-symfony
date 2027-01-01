<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/assets/fight-dark.svg">
  <img src="docs/assets/fight-light.svg" alt="Fight Symfony Starter" width="440">
</picture>

# Fight Symfony Starter

[![Build](https://github.com/johnnickell/project-symfony/actions/workflows/build.yml/badge.svg?branch=develop)](https://github.com/johnnickell/project-symfony/actions/workflows/build.yml)
[![PHP 8.5.14](https://img.shields.io/badge/PHP-8.5.14-777BB4?logo=php&logoColor=white)](composer.json)
[![Symfony 8.1](https://img.shields.io/badge/Symfony-8.1-334155)](composer.json)

Build a Symfony application with a React account workspace, Doctrine persistence and a native Console entry point.
[Fight Common](https://github.com/johnnickell/fight-common) provides validation and messaging.
[Fight AccessControl](https://github.com/johnnickell/fight-access-control) handles identity and permissions.

[Quick start](#quick-start) · [Account setup](docs/engineering/LOCAL_ACCOUNT.md) · [Local tooling](docs/engineering/LOCAL_TOOLING.md) · [Task board](planning/tasks/BOARD.md)

## Quick start

Install Docker with Compose and the [local tools](docs/engineering/LOCAL_TOOLING.md).
From the main checkout, run the following commands.

```sh
if [ ! -e .env ]; then cp -n .env.example .env; fi
./bin/prepare
./bin/build
```

Use the HTTPS origin printed after readiness. Run `./bin/doctor` to diagnose the local PHP environment.

## Invite the first local administrator

Follow the [account guide](docs/engineering/LOCAL_ACCOUNT.md) to prepare the database and mail delivery.
On a fresh installation, replace the example address with your own.

```sh
./bin/console access:bootstrap:admin admin@example.com --confirm
```

Keep the User ID for recovery. The account stays pending until the recipient activates it.

## Development

| Command | Purpose |
| --- | --- |
| `./bin/build` | Run the selected checks |
| `./bin/phpunit` | Run PHP tests in the prepared checkout |
| `./bin/planning-check` | Check planning records offline |

See [frontend development and the account API](docs/engineering/ACCOUNT_CLIENT.md) for asset builds and API exports.
