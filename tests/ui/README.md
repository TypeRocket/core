# Core UI tests

Browser tests for TypeRocket Core, run with [Playwright](https://playwright.dev). They open a local TypeRocket site, look at the fields `core.css` styles, and compare pictures and colour values against saved baselines.

This folder is not part of the Composer package (`/tests` is `export-ignore`). Pro has the same kind of tests in `vendor/typerocket/professional/tests/ui`.

## What is covered

`specs/core-css.spec.js` covers the parts of `core.css` that take their accent colour from the admin colour scheme. Every test runs once per scheme.

| Area | Checks |
|---|---|
| Form fields | text with a character count, toggle, select, items, repeater, at rest |
| Toggle | focus ring |
| Select | focus state |
| Searchable select (Chosen) | open with a highlighted option, filtered by typing, picking an option |
| Searchable multiple select | open, adding and removing options |
| Items | item focus |
| Search | results list with a hovered result |
| Repeater | group focus |
| Tabs | left and top layouts, hover, switching tabs |
| Colours | computed colour of each accent element and the CSS variables behind them |

`specs/data-grid.spec.js` captures the initial standalone and repeater grids in each colour scheme and tests spreadsheet paste, editing, and saving. It also checks cloning a repeater grid when TypeRocket Pro provides the clone control.

Run `npx playwright test data-grid.spec -g "nested repeaters and Matrix"` for nested grid regressions. The fixture supplies duplicate controls for these test rows and its cloneable Matrix panel so the tests also run with Core alone. They cover Ajax insertion, repeat initialization, dormant templates, independent histories, input names, typed cells, reordering, removal, and a WordPress save and reload. Run `npx playwright test data-grid-csv.spec` for CSV import and file-backed saves.

The `repeater-fields` spec exercises `trcoreui_rows` with saved, inserted and duplicated parent and child rows. It checks that templates stay inactive, reinitialization preserves controls, and form submissions keep each row’s values separate. The `field-controls` spec also tests explicit label tooltips. Run both with `npx playwright test repeater-fields field-controls`.

`specs/field-buttons.spec.js` checks Compact sizing for single-line inputs, selects, buttons, and control rows, plus the default submit size in the [TypeRocket Field Buttons demo](http://localhost:8080/wp-admin/admin.php?page=trcoreui_buttons&tr_dev_tools=off).
Open a color or date picker, hover over the sample Builder thumbnail, or open Grid History to see their controls.
The demo also links to a file-backed grid for Download CSV and saved revisions.

Every test also fails on a JavaScript error.

## Setup

You need the local environment from `dev/README.md` running first.

1. Copy the fixture plugins into the test site. Keep the copies local.

   ```bash
   mkdir -p wordpress/wp-content/mu-plugins
   cp vendor/typerocket/core/tests/ui/fixtures/tr-core-ui-fixture.php wordpress/wp-content/mu-plugins/
   cp vendor/typerocket/core/tests/ui/fixtures/tr-data-grid-ui-fixture.php wordpress/wp-content/mu-plugins/
   ```

2. Install Playwright (Node 20 or newer):

   ```bash
   cd vendor/typerocket/core/tests/ui
   npm install
   npx playwright install chromium
   ```

## Running

From `vendor/typerocket/core/tests/ui`:

```bash
TR_UI_BASE_URL=http://localhost:8080 npx playwright test
```

The run makes one admin user per colour scheme (`tr_ui_<scheme>`), signs each in, and deletes the users and their drafts when it ends. It uses WP-CLI through Docker to do that.

| Variable | Default | Purpose |
|---|---|---|
| `TR_UI_BASE_URL` | `http://localhost:8080` | Address of the test site |
| `TR_UI_SCHEMES` | `modern,fresh,coffee,midnight` | Admin colour schemes to test |
| `TR_UI_WP` | `docker compose exec -T php wp --allow-root --path=/var/www/html/wordpress` | How to run WP-CLI, from the root project |
| `TR_UI_ROOT` | five folders up | Root project folder |
| `TR_UI_CORE_CSS` | not set | A `core.css` file to serve instead of the site's |
| `TR_UI_SNAPSHOT_SET` | `default` | Name of the baseline set to read and write |

After a failed run, open the report to see expected, actual, and difference pictures side by side:

```bash
npx playwright show-report
```

## Data grid preview

Open [a new fixture draft](http://localhost:8080/wp-admin/post-new.php?post_type=tr_ui_data_grid&tr_dev_tools=off) as a local WordPress admin. The draft starts with a standalone grid and a repeater with two grids. Save the draft to try the normal post editing flow.

Open [nested Repeater grids](http://localhost:8080/wp-admin/post-new.php?post_type=tr_ui_grid_repeater&tr_dev_tools=off) or [Matrix grids](http://localhost:8080/wp-admin/post-new.php?post_type=tr_ui_grid_matrix&tr_dev_tools=off) to check copies manually. Add a panel, add a batch, paste several rows, then duplicate the panel. Change a cell in the copy and move the panel above the original. Save and reload to verify that each panel retained its own values.

## Baselines

Baselines are in `__screenshots__/<set>/` and are not committed. A baseline is only valid for the machine and browser build that made it: fonts and anti-aliasing differ between operating systems, and the comparison allows no differing pixels so that a small colour change fails.

**Make your own baselines before you change anything, then compare after.**

```bash
TR_UI_BASE_URL=http://localhost:8080 npx playwright test --update-snapshots
```

## Checking a CSS change

The site serves a copy of the built CSS, so a Sass change is not visible until it is built and published. To check a change before that, serve each build from a file.

```bash
# 1. Baseline from the committed CSS
git -C ../.. show HEAD:assets/dist/css/core.css > /tmp/core-before.css
TR_UI_CORE_CSS=/tmp/core-before.css TR_UI_SNAPSHOT_SET=compare npx playwright test --update-snapshots

# 2. Build, then compare the new CSS against the baseline
(cd ../.. && npm run production)
TR_UI_CORE_CSS=$PWD/../../assets/dist/css/core.css TR_UI_SNAPSHOT_SET=compare npx playwright test
```

Every failure in step 2 is a visible difference between the two builds. Check each one in the report and decide whether it is wanted. A picture that changes size means the layout moved, not just a colour.

When two rules set the same property, the one with the more specific selector wins, whatever the order. Check the `colours` test output for an accent element whose colour did not follow the scheme.
