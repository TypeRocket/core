---
name: typerocket-core-compatibility
description: Maintain TypeRocket Core compatibility across PHP 8.4 and 8.5, WordPress, and upgrades from v6 to v7. Use for public PHP APIs, WordPress hooks, config defaults and migrations, or changes spanning Core, optional Pro, and the Composer starter.
---

# TypeRocket Core compatibility

## Trace the existing contract

1. Start with the normal caller and nearby tests. Check its other callers, subclasses, WordPress hook registrations, and the relevant history for constraints the current code may not explain.
2. Check what callers see when the operation succeeds, fails, or is skipped. Preserve the return, exception, notices, side effects, argument names, and filter or action priority where callers rely on them. Keep PHP compatibility edits limited to the affected behavior. Review any automated migration output before applying it.
3. Follow the change through a fresh starter, an existing application with its original config and data, and Pro when it extends the affected path. Verify supported PHP versions for compatibility fixes.

Use positional arguments when calling PHP functions and methods in Core. Application code can use named arguments, so keep existing public parameter names stable.

Leave Core classes open to extension. Follow the controller and resolver conventions for typed HTTP dependencies. WordPress hooks can use a small adapter to call an instance method through [`Resolver::resolveCallable()`](../../../src/Core/Resolver.php).

## Place code in the right package

- Core owns framework behavior and reusable utilities. Its ordinary entry points must work in a Core-only Composer install, including when optional hooks run before Pro has loaded. Check availability at the boundary if Core has a reason to integrate with Pro.
- Pro owns paid implementations and can depend on Core. If moving a shared implementation into Core, preserve any existing Pro entry point at the original name. For example, Pro's `WordPressMailDriver` name remains an alias when the implementation is supplied by Core.
- The starter owns application wiring. Its `init.php` loads Composer, sets up the config path, and boots Core. Inspect the starter when tracing defaults or integration behavior. Change its files only when the work calls for it. Document user-applied config changes for upgrades that keep existing files.
- Keep public Core CI credential-free. Run Pro checks locally with an authorized checkout if the change warrants them. A CI fixture for an older starter belongs in Core's test setup.

## Preserve existing defaults

- Use the existing [`Config::get()`](../../../src/Core/Config.php) lookup with an explicit backward-compatible fallback. A new setting in the starter only covers installations that receive that file. For example, `fields.data_grid.validate_on_save` defaults to `false` in Core when the setting is absent, and apps can use the `data_grid` rule independently.
- Compare missing, explicit `false`, and enabled settings when adding an opt-in. Old configs can carry behavior that a fresh starter deliberately leaves off. Core's [mail service](../../../src/Services/MailerService.php), for example, keeps its register-time exception and honors an earlier `pre_wp_mail` result. Existing mail config can retain its legacy override, while new starter config leaves the override disabled.
- For release or dependency changes, check the package manifests and the installed application's Composer constraints. Keep existing starter stability settings unless a release explicitly changes them.
