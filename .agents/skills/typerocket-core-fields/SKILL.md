---
name: typerocket-core-fields
description: Develop TypeRocket Core form fields and WordPress admin UI. Use for grouped forms, Repeater templates and nested cloning, field validation and saving, Data Grid behavior, or accessible field controls.
---

# TypeRocket Core fields

## Follow the field lifecycle

1. Trace the public factory in [`BaseFields`](../../../src/Elements/BaseFields.php) to its implementation under [`src/Elements/Fields`](../../../src/Elements/Fields). Reuse the field's attribute, label, visibility, and translation conventions. Use the existing `typerocket-domain` text domain.
2. Compose input names through [`Field`](../../../src/Elements/Fields/Field.php) and [`FormConnectorTrait`](../../../src/Elements/Traits/FormConnectorTrait.php). Check form groups and extensions, a field's own group, and the Repeater row keys. The request prefix (`tr` by default) is a separate envelope. Write validator paths for the array the model or controller actually receives, which may already be scoped to a group.
3. Read [`Repeater.php`](../../../src/Elements/Fields/Repeater.php) and [`repeater.js`](../../../assets/js/tooling/repeater.js) before adding field JavaScript. Repeater templates mask inputs with `data-tr-name`. Live clones get their names, IDs, and context rewritten before callbacks run. Keep dormant templates inert and register live initialization with `TypeRocket.repeaterCallbacks`. Scope it to the live field, handle callbacks before insertion where applicable, and make initialization safe to call more than once.
4. Exercise a standalone field, empty or omitted optional values, a field inside grouped and nested Repeaters, and multiple fields in one live row. Add or clone rows, validate, save, and reload. Confirm that sibling fields remain independent and sparse Repeater keys survive.

## Validate and save a Data Grid

- Browser validation provides editor feedback. Use an explicit `data_grid` rule in the application model or controller when the server must enforce the grid schema. The starter setting `fields.data_grid.validate_on_save` opts in to save-time validation for marked model submissions. Keep its code fallback `false`.
- A model receiving the full grouped field data can use `'settings.groups.?.entries.?.grid' => '?data_grid'`. Each path `?` walks present Repeater row keys and allows an empty branch. The leading `?` on the rule accepts a missing or blank value and still checks the shape of a submitted array. Check the [fixture save flow](../../../tests/ui/fixtures/tr-data-grid-ui-fixture.php) for error handling and matched paths.
- After successful validation, save the normalized value from [`DataGridValues::normalize()`](../../../src/Utility/DataGridValues.php) at each matched path. Use the same trusted header mode and constraints for validation and normalization when supplying them. Keep the stored `columns`, `rows`, and optional `column_types` payload free of internal form transport markers. If using recursive model merging, treat the grid as a replacement value so deleted cells stay deleted.

## File-backed Data Grids

- `storeAsCsv()` enables the CSV editor. Use `tr_data_grid_csv_context()` on `typerocket_loaded` in a plugin or theme to register the name, resource type, and top-level fields a [context](../../../src/Utility/DataGridCsvContext.php) owns. WordPress contexts use the bound record and options use the context name as their shared site record key. Register a custom table as `model` with its exact TypeRocket model class and text-backed columns. The controller passes those fields through the normal model save, and the model's update policy authorizes access to the row. For manual integrations, register the resolver with the [CSV utility](../../../src/Utility/DataGridCsv.php), bind the field with `setCsvContext()`, and call `DataGridCsv::save()` from the app's save flow. Moving a Repeater row keeps its locator, and cloning a row allocates a new UUID.
- Resolve current values and revisions through the [CSV store](../../../src/Utility/DataGridCsvStore.php). Keep raw files and revision sidecars outside known public roots. A WordPress context registers the [authenticated handler](../../../src/Http/DataGridCsvDownload.php) for downloads and revision previews. Manual integrations can register that handler through `DataGridCsvService`. Use the loaded version when publishing to detect intervening file or schema changes.
- File-backed grids submit a compact payload under their own request prefix. Keep the CSV data out of the model's ordinary request fields. Exercise classic and Ajax saves, nested Repeater clones, external edits, and permission checks. Use the starter's private `paths.storage` directory when it sits outside the document root. Plugins and themes can set a private absolute directory with the `typerocket_data_grid_csv_path` filter.

## Build admin controls

- Reuse WordPress controls, including `button button-small`, button groups, Dashicons, and the bundled admin dialog where appropriate. Match the field's existing icon for the same action. Localize labels and name icon-only buttons for assistive technology.
- Give pointer and drag actions keyboard equivalents. Preserve visible focus, return it after menus or dialogs close, and announce add, move, and error state changes. Respect reduced-motion preferences. Render read-only cells as non-focusable text while preserving their submitted values.
- Data Grid history tracks row and column structure separately from typing. Moves keep live values. Restore removed rows and columns with their values and types, and prevent an undo or timeline jump from discarding edits.
- Use [`DataGridFieldTest`](../../../tests/Fields/DataGridFieldTest.php), [`DataGridValidationTest`](../../../tests/Fields/DataGridValidationTest.php), and the [Data Grid browser spec](../../../tests/ui/specs/data-grid.spec.js) as starting points for regression coverage.
