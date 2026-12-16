---
name: typerocket-core-build-test
description: Build and verify TypeRocket Core and connected packages. Use for Core and Pro Docker PHPUnit, PHP 8.4 and 8.5 CI, Vite output and PHP manifest compatibility, or Playwright regressions for the WordPress admin UI.
---

# TypeRocket Core builds and tests

## PHP tests

- Use the [local development guide](../../../dev/README.md) to set up a disposable WordPress and database installation. Run `docker/bin/phpunit` for Core and `docker/bin/phpunit-pro` for Pro from the starter directory. Focus a run with `--filter`, then run the full suites for runtime changes. Pro uses Core's PHPUnit and its own bootstrap.
- Core's [public CI workflow](../../../.github/workflows/tests.yml) uses PHP 8.4 and 8.5 with a Core-only starter. For local PHP version checks, set `PHP_VERSION` in the starter's local `.env` and rebuild the PHP service. Record missing prerequisites or skipped tests explicitly. Run tests that write to the same site or database in sequence.

## Vite and PHP manifests

1. Use `npm install` in the affected JavaScript package and build with `npm run production` or `npm run development`. Use a Node version supported by its build dependencies, such as Node 24 for the current toolchain. The shared [Vite helper](../../../lib/js/typerocket.vite.mjs) is part of Core's Composer distribution and is imported by the starter and Pro.
2. Preserve the existing Mix-compatible files and PHP lookups. Filenames, leading-slash keys, emitted paths, and version query strings are part of the contract. Keep classic JavaScript entries readable by WordPress' existing script enqueues.

   | Package | Manifest path relative to that checkout | Versioning |
   | --- | --- | --- |
   | Core | `assets/dist/mix-manifest.json` | `?id=` with a 20-character content hash |
   | Pro | `assets/dist/mix-pro.json` | `?id=` with a 20-character content hash |
   | Starter | `wordpress/assets/templates/mix-manifest.json` | Full content hash in production, bare paths in development |

3. Trace framework assets through [`CoreUpdate`](../../../src/Console/Commands/CoreUpdate.php) to the site's `wordpress/assets/typerocket` directory by default, then through [`System`](../../../src/Core/System.php). The updater merges the Pro manifest when Pro is available. The bundled starter theme calls [`Manifest::cache()`](../../../src/Utility/Manifest.php). The public starter helpers `tr_manifest_cache()` and `tr_manifest()` use the same manifest implementation. Keep starter theme outputs and framework publishing in their respective locations.
4. Use the [Core PHP build test](../../../tests/Assets/CoreBuildTest.php) and [starter PHP build test](../../../tests/Assets/RootBuildTest.php) in Core, and `tests/Assets/ProfessionalBuildTest.php` in Pro. The tests cover both build modes. Make Node and the relevant npm dependencies available to the PHP test environment, using packages for that environment's OS and architecture. These checks can skip when build prerequisites or the checkout under test are absent.

## Browser regressions

1. Run these for visible UI, interaction, or styling changes. Follow the [Core UI test guide](../../../tests/ui/README.md) or the corresponding Pro guide for fixtures, Chromium, and the local site URL.
2. Capture the baseline from the pre-change build with `npx playwright test --update-snapshots` from the appropriate `tests/ui` directory. Use the same browser, colour schemes, and `TR_UI_SNAPSHOT_SET` for the comparison. Keep baselines and fixture copies local.
3. Build the changed assets and verify the site actually serves them. From the starter, `docker compose exec php php galaxy core:update` publishes framework assets. Core's CSS-only comparison can also serve a specific file with `TR_UI_CORE_CSS`.
4. Run Playwright again without `--update-snapshots`. Review expected visual differences and test the relevant interactive paths, including keyboard use and save/reload for editable fields. Refresh baselines only for reviewed differences.
