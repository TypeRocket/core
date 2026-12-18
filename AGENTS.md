# Working on TypeRocket Core

This guide applies to the `TypeRocket/core` source checkout. Read the [local development guide](dev/README.md) for the Docker setup, test database, and fixture installation.

## Repository boundaries

| Repository | Role | Location in a local starter installation |
| --- | --- | --- |
| `TypeRocket/core` | Free, standalone WordPress framework. Composer maps `TypeRocket\` to `src/`. | `vendor/typerocket/core` |
| `TypeRocket/professional` | Paid, optional Composer package. Requires Core and supplies `TypeRocket\Pro\` classes and helpers. | `vendor/typerocket/professional`, when available |
| `TypeRocket/typerocket` | Starter distributed with `composer create-project`. Requires Core and supplies the application's `app/`, `config/`, WordPress entry points, and assets. | Project root |

- Treat these as separate Git checkouts. Confirm the repository and branch before editing. Leave staging, commits, pushes, tags, and pull requests to the maintainer unless explicitly authorized.
- Core must install, boot, and work without Pro. Keep Core's public CI independent of private packages and credentials. Gate optional Pro integrations before accessing their classes or helpers.
- Starter code and config become the installer's files. Existing sites can update Core while keeping older copies. Put development tooling and tests in the vendor source repos and keep local Docker files, `.env`, fixture copies, and screenshot baselines local. Update the source templates in [`dev/templates`](dev/templates) when a setup change belongs in the shared workflow.
- Keep this guide and `.agents/` in the Core source repository. [`.gitattributes`](.gitattributes) excludes them from distribution archives. Keep shipped runtime files and the shared Vite helper available to Composer installs.

## Coding standards

- Keep PHP 8.4 as the minimum and verify compatibility with PHP 8.5. Check the WordPress APIs and environments the change actually uses. Adopt new platform behavior where it improves compatibility or correctness.
- Use positional arguments in Core's PHP implementations. Preserve existing public parameter names for application callers that use named arguments.
- Keep Core classes extensible. Use the existing resolver for typed dependencies at HTTP entry points.
- Treat backward compatibility as a requirement across the v6-to-v7 upgrade. Preserve public names, signatures, defaults, return values, exceptions, hooks, saved values, and asset paths. Keep necessary PHP signature adjustments narrow and check overrides and callers.
- Make new application-wide behavior opt-in. Use a code-level fallback that preserves existing behavior when a starter config file or key is absent. Check old config keys as well as fresh installs when defaults differ.
- Make each patch small enough to review on its own. Follow the conventions in the surrounding code, reuse existing TypeRocket and WordPress APIs, and keep unrelated cleanup out of the patch. Comment the reason for a fallback, hook-order decision, or surprising invariant when it would otherwise be easy to miss.
- Test through the normal entry point, including existing stored data and previously supported configurations. Use a focused regression test when current coverage would miss the bug. Keep the intent of existing assertions intact and clean up any database records a test creates.

## Verification

Run `docker/bin/phpunit` and, with an authorized Pro checkout available, `docker/bin/phpunit-pro` from the local starter directory for runtime changes. Both wrappers accept `--filter` for focused iteration. Use the disposable local database described in the development guide. Run browser regressions for rendered UI, interaction, or styling changes. Report the PHP version, commands, results, and any skipped coverage with the affected file paths.

## Core skills

- [Compatibility and package boundaries](.agents/skills/typerocket-core-compatibility/SKILL.md) for PHP and WordPress upgrades, starter config, public APIs, and optional Pro integrations.
- [Fields and admin UI](.agents/skills/typerocket-core-fields/SKILL.md) for form naming, nested Repeaters, validation, and WordPress admin controls.
- [Builds and tests](.agents/skills/typerocket-core-build-test/SKILL.md) for Docker, browser regressions, Vite, and the PHP manifest contract.
