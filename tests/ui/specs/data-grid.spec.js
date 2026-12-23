const path = require('path');
const { test, expect } = require('@playwright/test');
const env = require('../env');
const { serveCssOverrides, watchForErrors } = require('../helpers');

const FIXTURE = '/wp-admin/post-new.php?post_type=tr_ui_data_grid&tr_dev_tools=off';
const DEEP_REPEATER_FIXTURE = '/wp-admin/post-new.php?post_type=tr_ui_grid_repeater&tr_dev_tools=off';
const MATRIX_FIXTURE = '/wp-admin/post-new.php?post_type=tr_ui_grid_matrix&tr_dev_tools=off';
const TYPED_GRID_FIXTURE = '/wp-admin/post-new.php?post_type=tr_ui_grid_types&tr_dev_tools=off';
const INVALID_GRID_FIXTURE = '/wp-admin/post-new.php?post_type=tr_ui_grid_invalid&tr_dev_tools=off';
const standalone = (page) => page.locator('#tr-grid-standalone .tr-data-grid');
const repeater = (page) => page.locator('#tr-grid-nested .tr-repeater');
const repeaterGroups = (page) => repeater(page).locator('.tr-repeater-fields > .tr-repeater-group');
const columns = (grid) => grid.locator('.tr-data-grid-column');
const headings = (grid) => grid.locator('.tr-data-grid-heading');
const allRows = (grid) => grid.locator('.tr-data-grid-row');
const rows = (grid) => grid.locator('.tr-data-grid-row:not(:first-child)');
const cells = (row) => row.locator('.tr-data-grid-value');
const action = (scope, name) => scope.locator(`[data-tr-grid-action="${name}"]`);
const divider = (scope, axis) => scope.locator(`[data-tr-grid-insert="${axis}"]`);
const dragLabel = (scope) => scope.locator('[data-tr-grid-drag]');
const toggle = (scope) => scope.locator('[data-tr-grid-toggle]');
const menu = (scope) => scope.locator('.tr-data-grid-menu');
const status = (grid) => grid.locator('.tr-data-grid-status');
const historyAction = (grid, name) => grid.locator(`[data-tr-grid-history-action="${name}"]`);
const historyOpen = (grid) => grid.locator('[data-tr-grid-history-open]');
const historyDialog = (page) => page.getByRole('dialog', { name: 'Grid history' });
const historyEntries = (scope) => scope.locator('.tr-data-grid-history-list li');
const historyEntry = (scope, label) => historyEntries(scope).filter({ hasText: label });
const historyRestore = (entry) => entry.locator('[data-tr-grid-history-target]');
const historyConfirmation = (entry) => entry.locator('.tr-data-grid-history-confirmation');
const groupTitle = (group) => group.locator('input[name$="[fixture_group_title]"]');
const groupGrid = (group) => group.locator('.tr-data-grid');

const groupItems = (repeatable) => repeatable.locator(':scope > .tr-repeater-fields > .tr-repeater-group');
const addGroup = (repeatable) => repeatable.locator(':scope > .controls .tr-repeater-action-add').click();
const duplicateGroup = (group) => group.locator(':scope > .tr-repeater-controls .tr-repeater-clone').click();
const firstCell = (grid) => cells(rows(grid).first()).first();

async function repeatInitialization(group) {
  await group.evaluate((element) => {
    for (const callback of TypeRocket.repeaterCallbacks) callback(jQuery(element));
  });
}

async function chooseAction(item, name) {
  await toggle(item).click();
  await action(item, name).click();
}

async function actionPanelId(item) {
  const id = await toggle(item).getAttribute('aria-controls');
  expect(id).toBeTruthy();
  await expect(menu(item)).toHaveAttribute('id', id);
  return id;
}

async function dragPoints(handle, target, horizontal, after) {
  await handle.scrollIntoViewIfNeeded();
  await target.scrollIntoViewIfNeeded();
  const start = await handle.boundingBox();
  const end = await target.boundingBox();
  const edge = after ? 0.8 : 0.2;
  return [
    { x: start.x + start.width / 2, y: start.y + start.height / 2 },
    { x: end.x + end.width * (horizontal ? edge : 0.5), y: end.y + end.height * (horizontal ? 0.5 : edge) },
  ];
}

async function dragItem(page, handle, target, horizontal = false, after = true, beforeDrop) {
  const [start, end] = await dragPoints(handle, target, horizontal, after);
  await page.mouse.move(start.x, start.y);
  await page.mouse.down();
  await page.mouse.move(end.x, end.y, { steps: 10 });
  await beforeDrop?.();
  await page.mouse.up();
}

async function expectColumnHighlight(grid, index, highlight = 'tr-data-grid-result-column') {
  await expect(columns(grid).nth(index)).toHaveClass(new RegExp(`\\b${highlight}\\b`));
  const markedCells = grid.locator(`tbody .tr-data-grid-cell:nth-of-type(${index + 1}).${highlight}`);
  await expect(markedCells).toHaveCount(await allRows(grid).count());
}

async function hoverDivider(page, button) {
  await button.scrollIntoViewIfNeeded();
  const box = await button.boundingBox();
  const x = box.x + box.width / 2;
  const y = box.y + box.height / 2;
  await page.mouse.move(x, y);
  await expect(button.locator('.tr-data-grid-insert-icon')).toHaveCSS('opacity', '1');
  return { x, y };
}

async function pasteGrid(input, text) {
  await input.focus();
  await input.evaluate((element, value) => {
    const clipboardData = new DataTransfer();
    clipboardData.setData('text/plain', value);
    element.dispatchEvent(new ClipboardEvent('paste', { bubbles: true, cancelable: true, clipboardData }));
  }, text);
}

async function expectGrid(grid, columns, values) {
  await expect(headings(grid)).toHaveCount(columns.length);
  for (const [column, heading] of columns.entries()) {
    await expect(headings(grid).nth(column)).toHaveValue(heading);
  }

  await expect(rows(grid)).toHaveCount(values.length);
  for (const [row, rowValues] of values.entries()) {
    const inputs = cells(rows(grid).nth(row));
    await expect(inputs).toHaveCount(rowValues.length);
    for (const [column, value] of rowValues.entries()) {
      await expect(inputs.nth(column)).toHaveValue(value);
    }
  }
}

async function expectStaticCell(control, value) {
  await expect(control).toHaveAttribute('type', 'hidden');
  await expect(control).toHaveValue(value);
  const text = control.locator('..').locator('.tr-data-grid-read-only-value');
  await expect(text).toHaveText(value);
  if (value) {
    await expect(text).toBeVisible();
  }
  return text;
}

async function saveDraftAndReload(page, title) {
  await page.locator('#title').fill(title);
  await Promise.all([
    page.waitForURL(/\/wp-admin\/post\.php\?/),
    page.locator('#save-post').click(),
  ]);
  await page.reload();
  await expect(page.locator('#title')).toHaveValue(title);
}

async function expectDeepEntryNames(group, counts, notes) {
  const title = group.locator('input[name$="[fixture_deep_entry_title]"]');
  const name = await title.getAttribute('name');
  expect(name).toMatch(/^tr\[fixture_deep_groups\]\[\d+\]\[fixture_deep_entries\]\[\d+\]\[fixture_deep_entry_title\]$/);
  const prefix = name.slice(0, -'[fixture_deep_entry_title]'.length);
  await expect(headings(counts).first()).toHaveAttribute('name', prefix + '[fixture_deep_counts][columns][]');
  await expect(cells(rows(counts).first()).first()).toHaveAttribute('name', prefix + '[fixture_deep_counts][rows][0][]');
  await expect(headings(notes).first()).toHaveAttribute('name', prefix + '[fixture_deep_notes][columns][]');
  await expect(cells(rows(notes).first()).first()).toHaveAttribute('name', prefix + '[fixture_deep_notes][rows][0][]');
  return prefix;
}

for (const scheme of env.schemes) {
  test.describe(`data grid in the ${scheme} scheme`, () => {
    test.use({ storageState: path.join(env.authDir, `${scheme}.json`) });

    let errors;

    test.beforeEach(async ({ page }) => {
      errors = watchForErrors(page);
      await serveCssOverrides(page);
      await page.goto(FIXTURE);
      await expect(page.locator('body')).toHaveClass(new RegExp(`admin-color-${scheme}`));
    });

    test.afterEach(() => {
      expect(errors, 'JavaScript errors on the page').toEqual([]);
    });

    test('initial standalone and repeater grids', async ({ page }) => {
      const grid = standalone(page);
      await expectGrid(grid, ['Item', 'Quantity'], [['Pencils', '12'], ['Folders', '8']]);
      await expect(grid).toHaveScreenshot(`data-grid-standalone-${scheme}.png`);
      await expect(repeater(page)).toHaveScreenshot(`data-grid-repeater-${scheme}.png`);
      if (scheme === 'modern') {
        const nested = groupGrid(repeaterGroups(page).first());
        await expect(dragLabel(columns(grid))).toHaveText(['A', 'B']);
        await expect(dragLabel(allRows(grid))).toHaveText(['1', '2', '3']);
        await expect(dragLabel(columns(nested))).toHaveText(['A', 'B']);
        await expect(dragLabel(allRows(nested))).toHaveText(['1', '2']);
        const column = columns(grid).first();
        await dragLabel(column).click();
        await expect(toggle(column)).toHaveAttribute('aria-expanded', 'false');
        await toggle(column).click();
        await expect(menu(column)).toHaveScreenshot('data-grid-column-actions-modern.png');
        await page.keyboard.press('Escape');

        const row = rows(grid).first();
        await toggle(row).focus();
        await page.keyboard.press('Enter');
        await expect(menu(row).locator('.tr-data-grid-menu-title')).toHaveText('Row 2 actions');
        await expect(menu(row)).toHaveScreenshot('data-grid-row-actions-modern.png');
      }
    });

    if (scheme === 'modern') {
      test('labels wide grids past column Z', async ({ page }) => {
        const grid = standalone(page);
        const values = Array.from({ length: 27 }, (_, index) => String(index + 1));
        const pasteTarget = cells(rows(grid).nth(1)).first();
        await pasteGrid(pasteTarget, [values.join('\t'), '28', '29'].join('\n'));
        await expect(pasteTarget).toBeFocused();
        await expect(status(grid)).toHaveText('Rows 4 through 5 added. Columns C through AA added.');
        const addedRows = allRows(grid).and(grid.locator('.tr-data-grid-result-row'));
        await expect(dragLabel(addedRows)).toHaveText(['4', '5']);
        await expect(columns(grid).and(grid.locator('.tr-data-grid-result-column'))).toHaveCount(25);
        await expectColumnHighlight(grid, 2);
        await expectColumnHighlight(grid, 26);
        await expect(columns(grid)).toHaveCount(27);
        await expect(dragLabel(columns(grid).nth(25))).toHaveText('Z');
        await expect(dragLabel(columns(grid).last())).toHaveText('AA');
        await expect(toggle(columns(grid).last())).toHaveAccessibleName('Column AA actions');
      });

      test('keeps history per grid and protects values in newly added rows and columns', async ({ page }) => {
        const grid = standalone(page);
        const sibling = groupGrid(repeaterGroups(page).first());
        const undo = historyAction(grid, 'undo');
        const redo = historyAction(grid, 'redo');
        const history = historyOpen(grid);
        await expect(undo).toBeDisabled();
        await expect(redo).toBeDisabled();
        await expect(history).toBeHidden();

        await action(grid, 'add-row').click();
        const dialog = historyDialog(page);
        await expect(history).toHaveAccessibleName('History');
        await history.click();
        await expect(dialog).toBeVisible();
        await expect(historyEntries(dialog).last()).toContainText('Row 4 added.');
        await page.keyboard.press('Escape');
        await expect(dialog).toBeHidden();
        await expect(history).toBeFocused();
        await expect(rows(grid)).toHaveCount(3);
        await undo.click();
        await expect(rows(grid)).toHaveCount(2);
        await expect(grid.getByRole('status')).toHaveText('Undid “Row 4 added.”');
        await expect(grid.locator('.tr-data-grid-feedback')).toHaveCSS('clip-path', 'inset(50%)');
        await redo.click();
        await expect(rows(grid)).toHaveCount(3);
        await expect(status(grid)).toHaveText('Redid “Row 4 added.”');

        const added = cells(rows(grid).last()).first();
        await added.fill('0');
        await undo.click();
        await expect(status(grid)).toHaveText('Clear the added cells before undoing this grid change.');
        await expect(grid.locator('.tr-data-grid-feedback')).toHaveCSS('clip-path', 'none');
        await expect(added).toHaveValue('0');
        await expect(rows(grid)).toHaveCount(3);
        await added.fill('');
        await undo.click();
        await expect(rows(grid)).toHaveCount(2);
        await expect(grid.locator('.tr-data-grid-feedback')).toHaveCSS('clip-path', 'inset(50%)');

        const pasteTarget = cells(rows(grid).last()).last();
        await pasteGrid(pasteTarget, '9\tNew column\n10\tNew row');
        await expect(rows(grid)).toHaveCount(3);
        await expect(columns(grid)).toHaveCount(3);
        await history.click();
        await expect(historyEntries(dialog).last()).toContainText('Row 4 added. Column C added.');
        await page.keyboard.press('Escape');
        await expect(dialog).toBeHidden();
        await expect(redo).toBeDisabled();
        await undo.click();
        await expect(status(grid)).toHaveText('Clear the added cells before undoing this grid change.');
        await expect(rows(grid)).toHaveCount(3);
        await expect(columns(grid)).toHaveCount(3);

        await cells(rows(grid).nth(1)).last().fill('');
        await cells(rows(grid).last()).nth(1).fill('');
        await cells(rows(grid).last()).last().fill('');
        await undo.click();
        await expectGrid(grid, ['Item', 'Quantity'], [['Pencils', '12'], ['Folders', '9']]);
        await redo.click();
        await expectGrid(grid, ['Item', 'Quantity', ''], [['Pencils', '12', ''], ['Folders', '9', ''], ['', '', '']]);
        await expect(grid).toHaveScreenshot('data-grid-structural-history-modern.png');
        await expect(historyAction(sibling, 'undo')).toBeDisabled();
        await expect(historyAction(sibling, 'redo')).toBeDisabled();
      });

      test('confirms history jumps and keeps a populated grid unchanged when a jump is blocked', async ({ page }) => {
        await page.clock.setFixedTime(new Date('2026-12-16T15:00:00Z'));
        await page.reload();
        const grid = standalone(page);
        const open = historyOpen(grid);
        const dialog = historyDialog(page);
        const addedRow = historyEntry(dialog, 'Row 4 added.');
        const movedColumn = historyEntry(dialog, 'Column C moved to column B.');
        const initial = historyEntry(dialog, 'Initial state');
        const confirm = (entry) => historyConfirmation(entry).getByRole('button', { name: 'Confirm' });
        const impact = (entry) => historyConfirmation(entry).locator('[data-tr-grid-history-impact]');

        await page.clock.setFixedTime(new Date('2026-12-16T15:00:05Z'));
        await action(grid, 'add-row').click();
        await page.clock.setFixedTime(new Date('2026-12-16T15:00:10Z'));
        await action(grid, 'add-column').click();
        await page.clock.setFixedTime(new Date('2026-12-16T15:00:15Z'));
        await chooseAction(columns(grid).last(), 'column-left');
        await page.clock.setFixedTime(new Date('2026-12-16T15:00:20Z'));
        await chooseAction(rows(grid).last(), 'remove-row');
        await historyAction(grid, 'undo').click();
        const firstRow = cells(rows(grid).first());
        await firstRow.nth(1).fill('Keep this');
        await firstRow.last().fill('13');
        const current = [['Pencils', 'Keep this', '13'], ['Folders', '', '8'], ['', '', '']];

        await open.click();
        await expect(dialog).toBeVisible();
        const help = dialog.locator('.tr-data-grid-history-help');
        await expect(help).toBeVisible();
        await expect(dialog.locator('.tr-data-grid-history-help + .tr-data-grid-history-list')).toBeVisible();
        await expect(dialog).toHaveAccessibleDescription(await help.textContent());
        await expect(historyRestore(addedRow)).toHaveText('Restore point');
        await expect(historyRestore(addedRow)).toHaveAccessibleName('Restore the point after Row 4 added.');
        await expect(historyRestore(initial)).toHaveAccessibleName('Restore initial state');
        await expect(historyRestore(movedColumn)).toHaveAttribute('aria-current', 'step');
        await expect(historyRestore(movedColumn)).toHaveText('Current point');
        await expect(historyRestore(movedColumn)).toBeDisabled();
        await expect(movedColumn.locator('.tr-data-grid-history-entry-row')).toHaveClass(/\btr-data-grid-history-current\b/);
        await expect(initial.locator('.dashicons-backup')).toBeVisible();
        await expect(addedRow.locator('.dashicons-plus-alt2')).toBeVisible();
        await expect(movedColumn.locator('.dashicons-arrow-left-alt2')).toBeVisible();
        await expect(historyEntry(dialog, 'Row 4 removed.').locator('.dashicons-no-alt')).toBeVisible();
        await expect(dialog).toHaveScreenshot('data-grid-history-modal-modern.png');

        const addedRowLine = addedRow.locator('.tr-data-grid-history-entry-row');
        const time = addedRow.locator('time');
        const createdAt = await time.getAttribute('datetime');
        expect(createdAt).toBe('2026-12-16T15:00:05.000Z');
        await expect(movedColumn.locator('time')).toHaveAttribute('datetime', '2026-12-16T15:00:15.000Z');
        const timestamp = await time.textContent();
        expect(timestamp).toMatch(/\S/);
        await addedRowLine.hover();
        await expect(addedRowLine).toHaveAttribute('title', timestamp);
        await expect(historyRestore(addedRow)).toHaveAccessibleDescription(timestamp);

        await historyRestore(addedRow).click();
        const confirmation = historyConfirmation(addedRow);
        await expect(addedRow.locator(':scope > .tr-data-grid-history-entry-row + .tr-data-grid-history-confirmation')).toBeVisible();
        await expect(confirmation.getByText('Restore this point?')).toBeVisible();
        await expect(impact(addedRow)).toBeVisible();
        await expect(impact(addedRow)).toHaveText('Undo 2 later changes.');
        await expect(confirm(addedRow)).toBeVisible();
        await expect(historyConfirmation(movedColumn)).toBeHidden();
        await expect(dialog).toHaveScreenshot('data-grid-history-confirmation-modern.png');
        await confirmation.getByRole('button', { name: 'Cancel' }).click();
        await expect(confirmation).toBeHidden();
        await expect(historyRestore(addedRow)).toBeFocused();
        await expect(time).toHaveAttribute('datetime', createdAt);
        await expect(historyRestore(movedColumn)).toHaveAttribute('aria-current', 'step');
        await expectGrid(grid, ['Item', '', 'Quantity'], current);

        await historyRestore(addedRow).click();
        await page.keyboard.press('Escape');
        await expect(dialog).toBeVisible();
        await expect(confirmation).toBeHidden();
        await expect(historyRestore(addedRow)).toBeFocused();
        await page.keyboard.press('Escape');
        await expect(dialog).toBeHidden();
        await expect(open).toBeFocused();
        await open.click();
        await historyRestore(addedRow).click();
        await confirm(addedRow).click();
        await expect(dialog.getByText('Clear the added cells before undoing this grid change.')).toBeVisible();
        await expectGrid(grid, ['Item', '', 'Quantity'], current);
        await dialog.getByRole('button', { name: 'Close' }).click();
        await expect(dialog).toBeHidden();

        await firstRow.nth(1).fill('');
        await open.click();
        await historyRestore(addedRow).click();
        await confirm(addedRow).click();
        await expect(dialog).toBeHidden();
        await expect(open).toBeFocused();
        await expectGrid(grid, ['Item', 'Quantity'], [['Pencils', '13'], ['Folders', '8'], ['', '']]);

        await action(grid, 'add-row').click();
        await expect(rows(grid)).toHaveCount(4);
        await open.click();
        await expect(historyRestore(historyEntry(dialog, 'Row 5 added.'))).toHaveAttribute('aria-current', 'step');
        await historyRestore(movedColumn).click();
        await expect(historyConfirmation(movedColumn).getByText('Restore this point?')).toBeVisible();
        await expect(impact(movedColumn)).toHaveText('Undo 1 later change. Replay 2 changes.');
        await expect(confirmation).toBeHidden();
        await confirm(movedColumn).click();
        await expect(dialog).toBeHidden();
        await expectGrid(grid, ['Item', '', 'Quantity'], [['Pencils', '', '13'], ['Folders', '', '8'], ['', '', '']]);

        const { height } = page.viewportSize();
        await page.setViewportSize({ width: 320, height });
        await open.click();
        await historyRestore(initial).click();
        const prompt = historyConfirmation(initial).getByText('Restore this point?');
        await expect(prompt).toBeVisible();
        await expect(impact(initial)).toHaveText('Undo 3 later changes.');
        expect(await prompt.evaluate((element) => {
          const text = document.createRange();
          text.selectNodeContents(element);
          return text.getClientRects().length;
        })).toBe(1);
        await confirm(initial).click();
        await expect(dialog).toBeHidden();
        await expectGrid(grid, ['Item', 'Quantity'], [['Pencils', '13'], ['Folders', '8']]);
      });

      test('offers insertion at the index dividers and through keyboard actions', async ({ page }) => {
        const grid = standalone(page);
        const firstColumnDivider = divider(columns(grid).first(), 'column');
        const firstDataRow = rows(grid).first();
        const firstRowDivider = divider(firstDataRow, 'row');
        await expect(divider(columns(grid).last(), 'column')).toBeHidden();
        await expect(divider(rows(grid).last(), 'row')).toBeHidden();
        await expect(divider(grid.locator('.tr-data-grid-coordinates'), 'row')).toHaveCount(0);
        await expect(firstColumnDivider.locator('.tr-data-grid-insert-icon')).toHaveCSS('opacity', '0');
        await expect(firstRowDivider.locator('.tr-data-grid-insert-icon')).toHaveCSS('opacity', '0');

        const interior = cells(firstDataRow).first().locator('..');
        await interior.scrollIntoViewIfNeeded();
        const bounds = await interior.boundingBox();
        await page.mouse.move(bounds.x + bounds.width, bounds.y + bounds.height / 2);
        await expect(grid.locator('[data-tr-grid-insert]:hover')).toHaveCount(0);
        await expect(firstColumnDivider.locator('.tr-data-grid-insert-icon')).toHaveCSS('opacity', '0');
        await page.mouse.move(bounds.x + bounds.width / 2, bounds.y + bounds.height);
        await expect(grid.locator('[data-tr-grid-insert]:hover')).toHaveCount(0);
        await expect(firstRowDivider.locator('.tr-data-grid-insert-icon')).toHaveCSS('opacity', '0');

        const columnLine = await hoverDivider(page, firstColumnDivider);
        expect(columnLine.y).toBeLessThan((await allRows(grid).first().boundingBox()).y);
        await expect(grid).toHaveScreenshot('data-grid-column-divider-modern.png');
        await page.emulateMedia({ reducedMotion: 'no-preference' });
        await page.mouse.click(columnLine.x, columnLine.y);
        const addedHeading = headings(grid).nth(1);
        await expect(addedHeading).toBeFocused();
        await expectColumnHighlight(grid, 1);
        await expect(status(grid)).toHaveText('Column B added.');
        await expect.poll(() => addedHeading.locator('..').evaluate((cell) => {
          const opacity = Number(getComputedStyle(cell, '::after').opacity);
          return opacity > 0 && opacity < 0.9;
        }), { timeout: 1200, intervals: [50, 100] }).toBe(true);
        await addedHeading.fill('Storage');
        await expect(grid.locator('.tr-data-grid-result-column')).toHaveCount(0);
        await expect(status(grid)).toHaveText('Column B added.');
        await page.emulateMedia({ reducedMotion: 'reduce' });

        const rowLine = await hoverDivider(page, firstRowDivider);
        expect(rowLine.x).toBeLessThan((await interior.boundingBox()).x);
        await expect(grid).toHaveScreenshot('data-grid-row-divider-modern.png');
        await page.mouse.click(rowLine.x, rowLine.y);
        const addedRow = rows(grid).nth(1);
        const addedCell = cells(addedRow).first();
        await expect(addedCell).toBeFocused();
        await expect(addedRow).toHaveClass(/\btr-data-grid-result-row\b/);
        expect(await addedCell.locator('..').evaluate((cell) => getComputedStyle(cell, '::after').opacity)).toBe('1');
        await expect(status(grid)).toHaveText('Row 3 added.');
        await addedCell.fill('Markers');
        await cells(rows(grid).nth(1)).nth(1).fill('Supply closet');

        await toggle(allRows(grid).first()).focus();
        await page.keyboard.press('Enter');
        await page.keyboard.press('Tab');
        await expect(action(allRows(grid).first(), 'insert-row-before')).toBeFocused();
        await page.keyboard.press('Space');
        const firstCell = cells(allRows(grid).first()).first();
        await expect(firstCell).toBeFocused();
        await expect(allRows(grid).first()).toHaveClass(/\btr-data-grid-result-row\b/);
        await expect(status(grid)).toHaveText('Row 1 added.');
        await firstCell.fill('Tape');

        const groups = repeaterGroups(page);
        const north = groupGrid(groups.first());
        const south = groupGrid(groups.last());
        const northRow = rows(north).first();
        await toggle(northRow).focus();
        await page.keyboard.press('Enter');
        await expect(action(northRow, 'row-up')).toBeFocused();
        await page.keyboard.press('Tab');
        await expect(action(northRow, 'insert-row-before')).toBeFocused();
        await page.keyboard.press('Space');
        const addedNestedCell = cells(rows(north).first()).first();
        await expect(addedNestedCell).toBeFocused();
        await expect(north.getByRole('status')).toHaveText('Row 2 added.');
        await addedNestedCell.fill('Paper');

        await saveDraftAndReload(page, 'Spreadsheet divider insert regression');
        await expectGrid(grid, ['Tape', '', ''], [
          ['Item', 'Storage', 'Quantity'],
          ['Pencils', '', '12'],
          ['Markers', 'Supply closet', ''],
          ['Folders', '', '8'],
        ]);
        await expectGrid(north, ['Product', 'Units'], [['Paper', ''], ['Pens', '4']]);
        await expectGrid(south, ['Product', 'Units'], [['Erasers', '6']]);
      });

      test('drags rows and columns and keeps nested reordering in its grid', async ({ page }) => {
        const grid = standalone(page);
        await action(grid, 'add-column').click();
        await expectColumnHighlight(grid, 2);
        await expect(status(grid)).toHaveText('Column C added.');
        await headings(grid).last().fill('Location');
        await cells(rows(grid).first()).last().fill('Back room');
        await cells(rows(grid).last()).last().fill('Front desk');
        await action(grid, 'add-row').click();
        await expect(rows(grid).last()).toHaveClass(/\btr-data-grid-result-row\b/);
        await expect(grid.getByRole('status')).toHaveText('Row 4 added.');
        await expect(grid.locator('.tr-data-grid-feedback')).toHaveCSS('clip-path', 'inset(50%)');
        const newRow = cells(rows(grid).last());
        await expect(newRow.first()).toBeFocused();
        await expect(grid).toHaveScreenshot('data-grid-row-added-modern.png');
        await newRow.nth(0).fill('Markers');
        await newRow.nth(1).fill('3');
        await newRow.nth(2).fill('Shelf');

        await dragItem(page, dragLabel(rows(grid).first()), rows(grid).last());
        await expect(rows(grid).last()).toHaveClass(/\btr-data-grid-result-row\b/);
        await expect(status(grid)).toHaveText('Row 2 moved to row 4.');
        await dragItem(page, dragLabel(columns(grid).first()), columns(grid).last(), true, true, async () => {
          await expectColumnHighlight(grid, 2, 'tr-data-grid-drop-after');
          await expect(divider(columns(grid).first(), 'column')).toHaveCSS('visibility', 'hidden');
          await expect(divider(rows(grid).first(), 'row')).toHaveCSS('visibility', 'hidden');
          await expect(grid).toHaveScreenshot('data-grid-column-drop-guide-modern.png');
        });
        await expectColumnHighlight(grid, 2);
        await expect(status(grid)).toHaveText('Item moved from column A to column C.');
        await expect(grid).toHaveScreenshot('data-grid-column-moved-modern.png');
        const expectedHeadings = ['Quantity', 'Location', 'Item'];
        const expectedRows = [['8', 'Front desk', 'Folders'], ['3', 'Shelf', 'Markers'], ['12', 'Back room', 'Pencils']];
        await expectGrid(grid, expectedHeadings, expectedRows);

        await dragItem(page, dragLabel(allRows(grid).first()), allRows(grid).last());
        const [firstRow, ...remainingRows] = expectedRows;
        const reorderedRows = [...remainingRows, expectedHeadings];
        await expectGrid(grid, firstRow, reorderedRows);
        await expect(headings(grid).first()).toHaveAttribute('name', /\[columns\]\[\]$/);
        await expect(cells(rows(grid).last()).first()).toHaveAttribute('name', /\[rows\]\[2\]\[\]$/);
        await expect(dragLabel(allRows(grid))).toHaveText(['1', '2', '3', '4']);
        await expect(dragLabel(columns(grid))).toHaveText(['A', 'B', 'C']);

        const groups = repeaterGroups(page);
        const north = groupGrid(groups.first());
        const south = groupGrid(groups.last());
        await action(north, 'add-row').click();
        await cells(rows(north).last()).first().fill('Paper');
        await dragItem(page, dragLabel(rows(north).last()), dragLabel(rows(north).first()), false, false);
        await dragItem(page, dragLabel(rows(north).first()), rows(south).first());

        await saveDraftAndReload(page, 'Grid drag regression');
        await expectGrid(grid, firstRow, reorderedRows);
        await expect(groupTitle(groups.first())).toHaveValue('North');
        await expect(groupTitle(groups.last())).toHaveValue('South');
        await expectGrid(north, ['Product', 'Units'], [['Paper', ''], ['Pens', '4']]);
        await expectGrid(south, ['Product', 'Units'], [['Erasers', '6']]);
      });

      test('moves rows and columns through keyboard actions and restores focus', async ({ page }) => {
        const grid = standalone(page);
        const firstRow = rows(grid).first();
        const lastRow = rows(grid).last();
        const firstColumn = columns(grid).first();
        const lastColumn = columns(grid).last();

        await expect(toggle(firstRow)).toHaveAccessibleName('Row 2 actions');
        await toggle(firstRow).focus();
        await page.keyboard.press('Enter');
        await expect(toggle(firstRow)).toHaveAttribute('aria-expanded', 'true');
        await actionPanelId(firstRow);
        await expect(firstRow.getByRole('group', { name: 'Row 2 actions' })).toBeVisible();
        await expect(action(firstRow, 'row-up')).toBeFocused();
        await page.keyboard.press('Tab');
        await expect(action(firstRow, 'row-down')).toBeFocused();
        await page.keyboard.press('Space');
        await expect(toggle(lastRow)).toBeFocused();
        await expect(toggle(lastRow)).toHaveAttribute('aria-expanded', 'false');
        await expect(status(grid)).toHaveText('Row 2 moved to row 3.');

        await page.keyboard.press('ArrowDown');
        await expect(action(lastRow, 'row-up')).toBeFocused();
        await page.keyboard.press('ArrowDown');
        await expect(action(lastRow, 'insert-row-before')).toBeFocused();
        await page.keyboard.press('ArrowDown');
        await expect(action(lastRow, 'insert-row-after')).toBeFocused();
        await page.keyboard.press('ArrowUp');
        await expect(action(lastRow, 'insert-row-before')).toBeFocused();
        await page.keyboard.press('Shift+Tab');
        await expect(action(lastRow, 'row-up')).toBeFocused();
        await page.keyboard.press('End');
        await expect(action(lastRow, 'remove-row')).toBeFocused();
        await page.keyboard.press('Home');
        await expect(action(lastRow, 'row-up')).toBeFocused();
        await page.keyboard.press('Escape');
        await expect(toggle(lastRow)).toBeFocused();
        await expect(toggle(lastRow)).toHaveAttribute('aria-expanded', 'false');
        await expect(lastRow.getByRole('group', { name: 'Row 3 actions' })).toHaveCount(0);

        await expect(toggle(lastColumn)).toHaveAccessibleName('Column B actions');
        await toggle(lastColumn).focus();
        await page.keyboard.press('Space');
        await expect(action(lastColumn, 'column-left')).toBeFocused();
        await page.keyboard.press('Enter');
        await expect(toggle(firstColumn)).toBeFocused();
        await expect(status(grid)).toHaveText('Quantity moved from column B to column A.');
        await expectGrid(grid, ['Quantity', 'Item'], [['8', 'Folders'], ['12', 'Pencils']]);

        await page.keyboard.press('ArrowDown');
        const columnMenu = firstColumn.getByRole('group', { name: 'Column A actions' });
        await expect(columnMenu).toBeVisible();
        await actionPanelId(firstColumn);
        await expect(action(firstColumn, 'column-right')).toBeFocused();
        await page.keyboard.press('Tab');
        await page.keyboard.press('Tab');
        await page.keyboard.press('Tab');
        await expect(columnMenu.getByRole('button', { name: 'Duplicate', exact: true })).toBeFocused();
        await page.keyboard.press('Tab');
        const type = columnMenu.getByRole('combobox', { name: 'Column type' });
        await expect(type).toBeFocused();
        await page.keyboard.press('n');
        await expect(type).toHaveValue('number');
        await expect(grid.getByRole('status')).toHaveText('Column A type set to Number.');
        await page.keyboard.press('Tab');
        await expect(action(firstColumn, 'remove-column')).toBeFocused();
        await page.keyboard.press('Tab');
        await expect(toggle(lastColumn)).toBeFocused();
        await expect(toggle(firstColumn)).toHaveAttribute('aria-expanded', 'false');

        await toggle(lastRow).focus();
        await page.keyboard.press('Enter');
        await page.keyboard.press('End');
        await expect(action(lastRow, 'remove-row')).toBeFocused();
        await page.keyboard.press('Enter');
        await expect(rows(grid)).toHaveCount(1);
        await expect(toggle(firstRow)).toBeFocused();
        await expect(grid.getByRole('status')).toHaveText('Row 3 removed.');
      });

      test.describe('touch screens', () => {
        test.use({ viewport: { width: 390, height: 844 }, hasTouch: true });

        test('supports touch actions in a wide, scrollable grid', async ({ page, browserName }) => {
          if (browserName === 'chromium') {
            const grid = standalone(page);
            const [start, end] = await dragPoints(dragLabel(rows(grid).first()), dragLabel(rows(grid).last()), false, true);
            // Playwright only exposes tap for touch, so send the drag through Chromium.
            const device = await page.context().newCDPSession(page);
            try {
              await device.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [start] });
              await device.send('Input.dispatchTouchEvent', { type: 'touchMove', touchPoints: [end] });
              await device.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
            } finally {
              await device.detach();
            }
            await expectGrid(grid, ['Item', 'Quantity'], [['Folders', '8'], ['Pencils', '12']]);
            await expect(toggle(rows(grid).last())).toHaveAttribute('aria-expanded', 'false');
          }

          const grid = groupGrid(repeaterGroups(page).first());
          const scroll = grid.locator('.tr-data-grid-scroll');
          await action(grid, 'add-column').tap();
          await action(grid, 'add-column').tap();
          await expect(headings(grid)).toHaveCount(4);
          expect(await scroll.evaluate((element) => element.scrollWidth > element.clientWidth)).toBe(true);
          expect((await scroll.boundingBox()).width).toBeLessThan(390);

          const lastCell = cells(rows(grid).first()).last();
          await lastCell.fill('Accessible after scrolling');
          await expect(lastCell).toBeInViewport();
          await expect(lastCell).toHaveValue('Accessible after scrolling');

          const lastColumn = columns(grid).last();
          await headings(grid).last().fill('Location');
          await toggle(lastColumn).tap();
          expect((await toggle(lastColumn).boundingBox()).width).toBeGreaterThanOrEqual(44);
          await action(lastColumn, 'column-left').tap();
          await expect(headings(grid).nth(2)).toHaveValue('Location');
          await expect(cells(rows(grid).first()).nth(2)).toHaveValue('Accessible after scrolling');
        });
      });
    }

    test('edits, pastes and saves the grid', async ({ page }) => {
      const grid = standalone(page);
      const pasteTarget = cells(rows(grid).nth(1)).nth(1);
      await pasteGrid(pasteTarget, '15\t"Back ""stock""\nroom"\r\n0\tFront desk\r\n');
      await expect(pasteTarget).toBeFocused();
      await expect(rows(grid).last()).toHaveClass(/\btr-data-grid-result-row\b/);
      await expectColumnHighlight(grid, 2);
      await expect(status(grid)).toHaveText('Row 4 added. Column C added.');

      await expectGrid(grid, ['Item', 'Quantity', ''], [
        ['Pencils', '12', ''],
        ['Folders', '15', 'Back "stock" room'],
        ['', '0', 'Front desk'],
      ]);

      await headings(grid).first().fill('Product');
      await headings(grid).last().fill('Location');
      await cells(rows(grid).last()).first().fill('Markers');
      await chooseAction(columns(grid).last(), 'column-left');
      await chooseAction(rows(grid).first(), 'remove-row');
      await action(grid, 'add-column').click();
      await headings(grid).last().fill('Temporary');
      await chooseAction(columns(grid).last(), 'remove-column');
      await expect(grid.getByRole('status')).toHaveText('Column D removed.');

      await saveDraftAndReload(page, 'Standalone grid regression');
      await expectGrid(grid, ['Product', 'Location', 'Quantity'], [
        ['Folders', 'Back "stock" room', '15'],
        ['Markers', 'Front desk', '0'],
      ]);
    });

    test('keeps nested grids with their repeater rows after edits, reordering and saving', async ({ page }) => {
      const groups = repeaterGroups(page);
      await expect(groups).toHaveCount(2);
      await repeater(page).locator('.tr-repeater-action-add').click();
      await expect(groups).toHaveCount(3);

      const newGroup = groups.first();
      const newGrid = groupGrid(newGroup);
      const newPanelId = await actionPanelId(columns(newGrid).first());
      const existingPanelId = await actionPanelId(columns(groupGrid(groups.nth(1))).first());
      expect(newPanelId).not.toBe(existingPanelId);
      await groupTitle(newGroup).fill('West');
      await expectGrid(newGrid, ['Product', 'Units'], [['', '']]);
      await cells(rows(newGrid).first()).nth(0).fill('Rulers');
      await cells(rows(newGrid).first()).nth(1).fill('3');
      await action(newGrid, 'add-row').click();
      await cells(rows(newGrid).last()).nth(0).fill('Notebooks');
      await cells(rows(newGrid).last()).nth(1).fill('5');
      await chooseAction(rows(newGrid).last(), 'row-up');

      await newGroup.press('ArrowDown');
      await expect(groupTitle(groups.nth(0))).toHaveValue('North');
      await expect(groupTitle(groups.nth(1))).toHaveValue('West');

      await saveDraftAndReload(page, 'Nested grids regression');
      await expect(groups).toHaveCount(3);

      const expected = [
        ['North', [['Pens', '4']]],
        ['West', [['Notebooks', '5'], ['Rulers', '3']]],
        ['South', [['Erasers', '6']]],
      ];

      for (const [index, [title, values]] of expected.entries()) {
        const group = groups.nth(index);
        await expect(groupTitle(group)).toHaveValue(title);
        await expectGrid(groupGrid(group), ['Product', 'Units'], values);
      }

      await expectGrid(standalone(page), ['Item', 'Quantity'], [['Pencils', '12'], ['Folders', '8']]);
    });

    test('saves a cloned repeater grid independently when cloning is available', async ({ page }) => {
      const groups = repeaterGroups(page);
      await expect(groups).toHaveCount(2);
      const original = groups.first();
      const cloneButton = original.locator('.tr-repeater-clone');
      test.skip(!(await cloneButton.isVisible()), 'Repeater cloning requires TypeRocket Pro');

      await cells(rows(groupGrid(original)).first()).nth(1).fill('7');
      await cloneButton.click();
      await expect(groups).toHaveCount(3);

      const clone = groups.nth(1);
      const cloneGrid = groupGrid(clone);
      const clonePanelId = await actionPanelId(columns(cloneGrid).first());
      const originalPanelId = await actionPanelId(columns(groupGrid(original)).first());
      expect(clonePanelId).not.toBe(originalPanelId);
      await expectGrid(cloneGrid, ['Product', 'Units'], [['Pens', '7']]);
      await groupTitle(clone).fill('North copy');
      await headings(cloneGrid).first().fill('Stock');
      await cells(rows(cloneGrid).first()).nth(0).fill('Staplers');

      await saveDraftAndReload(page, 'Cloned grid regression');
      await expect(groups).toHaveCount(3);
      await expect(groupTitle(original)).toHaveValue('North');
      await expectGrid(groupGrid(original), ['Product', 'Units'], [['Pens', '7']]);
      await expect(groupTitle(clone)).toHaveValue('North copy');
      await expectGrid(cloneGrid, ['Stock', 'Units'], [['Staplers', '7']]);
      await expectGrid(groupGrid(groups.last()), ['Product', 'Units'], [['Erasers', '6']]);
    });
  });
}

if (env.schemes.includes('modern')) {
  test.describe('typed data grids', () => {
    test.use({ storageState: path.join(env.authDir, 'modern.json') });

    const columnType = (grid, index) => columns(grid).nth(index).locator('.tr-data-grid-column-type');

    async function setColumnType(grid, index, value) {
      await toggle(columns(grid).nth(index)).click();
      await columnType(grid, index).selectOption(value);
      await headings(grid).nth(index).focus();
    }

    async function expectValidity(input, valid) {
      await expect.poll(() => input.evaluate((element) => element.validity.valid)).toBe(valid);
    }

    async function expectMoneyDisplay(input, amount, currency) {
      const expected = await input.evaluate((element, { amount, currency }) => {
        const locale = element.ownerDocument.documentElement.lang || undefined;
        return new Intl.NumberFormat(locale, { style: 'currency', currency }).format(amount);
      }, { amount, currency });
      const display = input.locator('..').locator('.tr-data-grid-money-display');
      await expect(display).toBeVisible();
      await expect(display).toHaveText(expected);
      await expect(input).toHaveValue(amount);
    }

    test('duplicates live rows and columns beside the source and preserves edits through history and save', async ({ page }) => {
      const errors = watchForErrors(page);
      await serveCssOverrides(page);
      await page.goto(TYPED_GRID_FIXTURE);

      const grid = page.locator('#tr-grid-typed-standalone .tr-data-grid');
      const undo = historyAction(grid, 'undo');
      const redo = historyAction(grid, 'redo');
      const originalHeadings = ['Item', 'Unit rate', 'Price'];
      const first = ['Pencils', '12.40', '1.10'];
      const second = ['Folders', '8.10', '2.50'];
      await headings(grid).nth(1).fill('Unit rate');
      await setColumnType(grid, 1, 'money:GBP');
      await pasteGrid(cells(rows(grid).first()).first(), [first.join('\t'), second.join('\t')].join('\n'));

      const sourceRow = rows(grid).first();
      await toggle(sourceRow).press('Enter');
      const duplicateRowButton = menu(sourceRow).getByRole('button', { name: 'Duplicate', exact: true });
      await expect(duplicateRowButton.locator('.dashicons-admin-page')).toBeVisible();
      await duplicateRowButton.press('Enter');
      const rowCopy = rows(grid).nth(1);
      await expect(rowCopy).toHaveClass(/\btr-data-grid-result-row\b/);
      await expectGrid(grid, originalHeadings, [first, first, second]);

      await cells(rowCopy).first().fill('Fresh pencils');
      const editedRow = ['Fresh pencils', '12.40', '1.10'];
      await undo.click();
      await expectGrid(grid, originalHeadings, [first, second]);
      await redo.click();
      await expectGrid(grid, originalHeadings, [first, editedRow, second]);

      const sourceColumn = columns(grid).nth(1);
      await toggle(sourceColumn).click();
      await menu(sourceColumn).getByRole('button', { name: 'Duplicate', exact: true }).click();
      await expectColumnHighlight(grid, 2);
      const copiedHeadings = ['Item', 'Unit rate', 'Unit rate', 'Price'];
      await expectGrid(grid, copiedHeadings, [
        ['Pencils', '12.40', '12.40', '1.10'],
        ['Fresh pencils', '12.40', '12.40', '1.10'],
        ['Folders', '8.10', '8.10', '2.50'],
      ]);
      await expect(columnType(grid, 2)).toHaveValue('money:GBP');

      await setColumnType(grid, 2, 'money:EUR');
      await cells(rows(grid).nth(1)).nth(2).fill('14.50');
      const editedGrid = [
        ['Pencils', '12.40', '12.40', '1.10'],
        ['Fresh pencils', '12.40', '14.50', '1.10'],
        ['Folders', '8.10', '8.10', '2.50'],
      ];
      await undo.click();
      await expectGrid(grid, originalHeadings, [first, editedRow, second]);
      await redo.click();
      await expectGrid(grid, copiedHeadings, editedGrid);
      await expect(columnType(grid, 1)).toHaveValue('money:GBP');
      await expect(columnType(grid, 2)).toHaveValue('money:EUR');

      await action(grid, 'add-column').click();
      const dialog = historyDialog(page);
      await historyOpen(grid).click();
      const points = historyEntries(dialog);
      await expect(points).toHaveCount(5);
      const rowDuplicatePoint = points.nth(2);
      await expect(rowDuplicatePoint.locator('.dashicons-admin-page')).toBeVisible();
      await expect(points.nth(3).locator('.dashicons-admin-page')).toBeVisible();
      await historyRestore(rowDuplicatePoint).click();
      await historyConfirmation(rowDuplicatePoint).getByRole('button', { name: 'Confirm' }).click();
      await expect(dialog).toBeHidden();
      await expectGrid(grid, originalHeadings, [first, editedRow, second]);

      await historyOpen(grid).click();
      const blankColumnPoint = points.last();
      await historyRestore(blankColumnPoint).click();
      await historyConfirmation(blankColumnPoint).getByRole('button', { name: 'Confirm' }).click();
      await expect(dialog).toBeHidden();
      await expectGrid(grid, [...copiedHeadings, ''], editedGrid.map((row) => [...row, '']));
      await expect(columnType(grid, 2)).toHaveValue('money:EUR');
      await undo.click();

      await saveDraftAndReload(page, 'Duplicated Data Grid rows and columns');
      await expectGrid(grid, copiedHeadings, editedGrid);
      await expect(columnType(grid, 1)).toHaveValue('money:GBP');
      await expect(columnType(grid, 2)).toHaveValue('money:EUR');
      expect(errors, 'JavaScript errors on the page').toEqual([]);
    });

    test('limits duplication to editable cells and permitted rows and columns', async ({ page }) => {
      const errors = watchForErrors(page);
      await serveCssOverrides(page);
      await page.goto(TYPED_GRID_FIXTURE);

      const lockedHeader = page.locator('#tr-grid-locked-header .tr-data-grid');
      const noNewRows = page.locator('#tr-grid-no-row-additions .tr-data-grid');
      const structureLocked = page.locator('#tr-grid-golf-scorecard .tr-data-grid');
      await expect(action(allRows(lockedHeader).first(), 'duplicate-row')).toBeDisabled();
      await expect(action(columns(lockedHeader).last(), 'duplicate-column')).toBeDisabled();
      await expect(action(rows(noNewRows).first(), 'duplicate-row')).toBeDisabled();
      await expect(action(rows(structureLocked).first(), 'duplicate-row')).toBeDisabled();
      await expect(action(columns(structureLocked).last(), 'duplicate-column')).toBeDisabled();

      const readonlyColumn = page.locator('#tr-grid-readonly-column .tr-data-grid');
      await expect(action(columns(readonlyColumn).first(), 'duplicate-column')).toBeDisabled();
      await chooseAction(rows(readonlyColumn).last(), 'duplicate-row');
      await expect(rows(readonlyColumn)).toHaveCount(3);
      const rowCopy = cells(rows(readonlyColumn).last());
      await expectStaticCell(cells(rows(readonlyColumn).nth(1)).first(), 'South');
      await expectStaticCell(rowCopy.first(), '');
      await expect(rowCopy.last()).toHaveValue('Ready for delivery');

      const readonlyHeaders = page.locator('#tr-grid-readonly-headers .tr-data-grid');
      await chooseAction(columns(readonlyHeaders).last(), 'duplicate-column');
      await expectStaticCell(headings(readonlyHeaders).nth(1), 'Review notes');
      await expectStaticCell(headings(readonlyHeaders).nth(2), '');
      await expectGrid(readonlyHeaders, ['Phase', 'Review notes', ''], [
        ['Planning', 'Review pending', 'Review pending'],
      ]);
      expect(errors, 'JavaScript errors on the page').toEqual([]);
    });

    test('lock and addition options apply to headers, keyboard actions and paste', async ({ page }) => {
      const errors = watchForErrors(page);
      await serveCssOverrides(page);
      await page.goto(TYPED_GRID_FIXTURE);

      const locked = page.locator('#tr-grid-locked-header .tr-data-grid');
      const header = allRows(locked).first();
      const noNewRows = page.locator('#tr-grid-no-row-additions .tr-data-grid');
      await expectGrid(locked, ['Region', 'Inventory'], [['North', '12'], ['South', '8']]);
      await expect(headings(locked).first().locator('..')).toHaveAttribute('role', 'columnheader');
      await expect(rows(locked).first().locator('td[role="rowheader"] input')).toHaveValue('North');
      await expectStaticCell(headings(locked).first(), 'Region');
      await expect(cells(rows(locked).first()).first()).toBeEditable();
      await expect(action(locked, 'add-column')).toBeDisabled();
      await expect(action(locked, 'add-row')).toBeEnabled();
      await expect(divider(columns(locked).first(), 'column')).toBeHidden();
      await expect(action(columns(locked).first(), 'insert-column-after')).toBeDisabled();
      await expect(locked).toHaveScreenshot('data-grid-locked-header-column-modern.png');

      await expect(dragLabel(header)).not.toHaveAttribute('data-tr-grid-movable', 'true');
      await expect(action(header, 'row-down')).toBeDisabled();
      await expect(action(header, 'remove-row')).toBeDisabled();
      await expect(action(header, 'insert-row-before')).toBeDisabled();
      await expect(action(rows(locked).first(), 'row-up')).toBeDisabled();
      await dragItem(page, dragLabel(rows(locked).first()), header, false, false);
      await expect(headings(locked).first()).toHaveValue('Region');
      await expect(cells(rows(locked).first()).first()).toHaveValue('North');

      await toggle(header).focus();
      await page.keyboard.press('Enter');
      await expect(action(header, 'insert-row-after')).toBeFocused();
      await page.keyboard.press('Space');
      const firstEntry = cells(rows(locked).first()).first();
      await expect(firstEntry).toBeFocused();
      await firstEntry.fill('Central');

      await pasteGrid(cells(rows(locked).last()).first(), 'West\t9\tOverflow\nEast\t11\tOverflow');
      await expect(status(locked)).toHaveText('Row 5 added. Pasted cells outside the grid were skipped.');
      await expectGrid(locked, ['Region', 'Inventory'], [['Central', ''], ['North', '12'], ['West', '9'], ['East', '11']]);

      await expect(action(noNewRows, 'add-row')).toBeDisabled();
      await expect(action(noNewRows, 'add-column')).toBeEnabled();
      await expect(noNewRows.locator('.tr-data-grid-coordinates')).toBeHidden();
      await expect(noNewRows.locator('.tr-data-grid-row-actions').first()).toBeVisible();
      await expect(divider(allRows(noNewRows).first(), 'row')).toBeHidden();
      await expect(action(rows(noNewRows).first(), 'insert-row-before')).toBeDisabled();
      await expect(action(rows(noNewRows).first(), 'remove-row')).toBeDisabled();
      await expect(action(rows(noNewRows).first(), 'row-down')).toBeEnabled();
      await pasteGrid(cells(rows(noNewRows).last()).last(), 'Ready\tOwner\nOverflow\tOverflow');
      await expect(status(noNewRows)).toHaveText('Column C added. Pasted cells outside the grid were skipped.');
      await expectGrid(noNewRows, ['Phase', 'Status', ''], [['Planning', 'Complete', ''], ['Delivery', 'Ready', 'Owner']]);

      await saveDraftAndReload(page, 'Constrained grid regression');
      await expectGrid(locked, ['Region', 'Inventory'], [['Central', ''], ['North', '12'], ['West', '9'], ['East', '11']]);
      await expectGrid(noNewRows, ['Phase', 'Status', ''], [['Planning', 'Complete', ''], ['Delivery', 'Ready', 'Owner']]);
      await expectStaticCell(headings(locked).first(), 'Region');
      await expect(action(locked, 'add-column')).toBeDisabled();
      await expect(action(noNewRows, 'add-row')).toBeDisabled();
      expect(errors, 'JavaScript errors on the page').toEqual([]);
    });

    test('keeps independent read-only headers static and saves edits to neighboring cells', async ({ page }) => {
      const errors = watchForErrors(page);
      await serveCssOverrides(page);
      await page.goto(TYPED_GRID_FIXTURE);

      const columnOnly = page.locator('#tr-grid-readonly-column .tr-data-grid');
      const both = page.locator('#tr-grid-readonly-headers .tr-data-grid');
      const firstColumn = columns(columnOnly).first();
      const firstEntry = cells(rows(columnOnly).first());
      await expect(headings(columnOnly).last()).toBeEditable();
      await expect(firstEntry.first().locator('..')).toHaveAttribute('role', 'rowheader');
      const staticLabel = await expectStaticCell(firstEntry.first(), 'North');
      await expect(firstEntry.last()).toBeEditable();
      await expect(dragLabel(firstColumn)).not.toHaveAttribute('data-tr-grid-movable', 'true');
      await expect(action(firstColumn, 'remove-column')).toBeDisabled();
      await expect(action(columns(columnOnly).last(), 'remove-column')).toBeDisabled();
      await expect(action(rows(columnOnly).first(), 'remove-row')).toBeEnabled();
      await expect(action(firstColumn, 'insert-column-before')).toBeDisabled();
      await expect(action(columns(columnOnly).last(), 'column-left')).toBeDisabled();

      await staticLabel.click();
      await expect(staticLabel).not.toBeFocused();
      await expect(firstEntry.first()).not.toBeFocused();
      await firstEntry.last().focus();
      await staticLabel.evaluate((label) => label.focus());
      await firstEntry.first().evaluate((control) => control.focus());
      await expect(firstEntry.last()).toBeFocused();
      await page.keyboard.press('Shift+Tab');
      await expect(toggle(rows(columnOnly).first())).toBeFocused();

      await headings(columnOnly).last().fill('Delivery notes');
      await pasteGrid(firstEntry.last(), 'Review complete\nReady for delivery');
      await expectStaticCell(firstEntry.first(), 'North');
      await expect(firstEntry.last()).toHaveValue('Review complete');
      await action(columnOnly, 'add-row').click();
      const added = cells(rows(columnOnly).last());
      await expectStaticCell(added.first(), '');
      await expect(added.last()).toBeFocused();
      await added.last().fill('Inventory check');

      const bothEntry = cells(rows(both).first());
      await expectStaticCell(headings(both).last(), 'Review notes');
      await expectStaticCell(bothEntry.first(), 'Planning');
      await expect(bothEntry.last()).toBeEditable();
      await pasteGrid(bothEntry.last(), 'Ready\nFollow-up');
      await expectGrid(both, ['Phase', 'Review notes'], [['Planning', 'Ready'], ['', 'Follow-up']]);
      await expect(status(both)).toHaveText('Row 3 added.');

      await saveDraftAndReload(page, 'Read-only Data Grid headers');
      await expectGrid(columnOnly, ['Region', 'Delivery notes'], [
        ['North', 'Review complete'],
        ['South', 'Ready for delivery'],
        ['', 'Inventory check'],
      ]);
      await expectGrid(both, ['Phase', 'Review notes'], [['Planning', 'Ready'], ['', 'Follow-up']]);
      await expectStaticCell(cells(rows(columnOnly).last()).first(), '');
      await expectStaticCell(headings(both).last(), 'Review notes');
      expect(errors, 'JavaScript errors on the page').toEqual([]);
    });

    test('keeps the golf scorecard fixed and allows numeric yardage edits', async ({ page }) => {
      const errors = watchForErrors(page);
      await serveCssOverrides(page);
      await page.goto(TYPED_GRID_FIXTURE);

      const fixture = page.locator('#tr-grid-golf-scorecard');
      const scorecard = fixture.locator('.tr-data-grid');
      const holeHeadings = headings(scorecard);
      const teeHeadings = scorecard.locator('[role="rowheader"] .tr-data-grid-value');
      const firstYardage = cells(rows(scorecard).first()).nth(1);
      const lastYardage = cells(rows(scorecard).last()).last();
      await expect(fixture.locator('.tr-form-field-help')).toHaveText("Enter each hole's distance in yards.");
      await expect(holeHeadings).toHaveCount(19);
      expect(await holeHeadings.evaluateAll((inputs) => inputs.map((input) => input.value))).toEqual([
        'Tee', ...Array.from({ length: 18 }, (_, index) => String(index + 1)),
      ]);
      await expectStaticCell(holeHeadings.last(), '18');
      expect(await teeHeadings.evaluateAll((inputs) => inputs.map((input) => input.value))).toEqual(['Blue', 'White', 'Red']);
      await expectStaticCell(teeHeadings.first(), 'Blue');
      await expect(firstYardage).toBeEditable();
      await expect(firstYardage).toHaveAttribute('inputmode', 'decimal');
      await expect(scorecard.locator('.tr-data-grid-coordinates')).toBeHidden();
      await expect(scorecard.locator('.tr-data-grid-row-actions').first()).toBeHidden();
      await expect(scorecard.getByRole('button', { name: 'Wrap text' })).toHaveCount(0);
      await expect(historyOpen(scorecard)).toHaveCount(0);
      await expect(action(scorecard, 'add-column')).toBeDisabled();
      await expect(action(scorecard, 'add-row')).toBeDisabled();
      await expect(action(columns(scorecard).last(), 'remove-column')).toBeDisabled();
      await expect(action(columns(scorecard).last(), 'column-left')).toBeDisabled();
      await expect(action(rows(scorecard).last(), 'remove-row')).toBeDisabled();
      await expect(action(rows(scorecard).last(), 'row-up')).toBeDisabled();
      await expect.poll(() => scorecard.locator('.tr-data-grid-scroll').evaluate((viewport) =>
        viewport.scrollWidth > viewport.clientWidth)).toBe(true);
      await expect(fixture).toHaveScreenshot('data-grid-golf-scorecard-modern.png');

      await firstYardage.fill('406');
      await pasteGrid(lastYardage, '351\t900\n901\t902');
      await expect(status(scorecard)).toHaveText('Pasted cells outside the grid were skipped.');
      await expect(lastYardage).toHaveValue('351');
      await expect(rows(scorecard)).toHaveCount(3);
      await expect(holeHeadings).toHaveCount(19);

      await saveDraftAndReload(page, 'Fixed golf scorecard');
      await expect(firstYardage).toHaveValue('406');
      await expect(lastYardage).toHaveValue('351');
      await expect(rows(scorecard)).toHaveCount(3);
      await expect(holeHeadings).toHaveCount(19);
      expect(await teeHeadings.evaluateAll((inputs) => inputs.map((input) => input.value))).toEqual(['Blue', 'White', 'Red']);
      expect(errors, 'JavaScript errors on the page').toEqual([]);
    });

    test('wraps long text in one grid and preserves editable values through save', async ({ page }) => {
      const errors = watchForErrors(page);
      await serveCssOverrides(page);
      await page.goto(TYPED_GRID_FIXTURE);

      const fixture = page.locator('#tr-grid-readonly-column');
      const grid = fixture.locator('.tr-data-grid');
      const noWrapGrid = page.locator('#tr-grid-no-wrap .tr-data-grid');
      const comparison = page.locator('#tr-grid-wrap-comparison');
      const other = page.locator('#tr-grid-readonly-headers .tr-data-grid');
      const wrap = grid.getByRole('button', { name: 'Wrap text' });
      const otherWrap = other.getByRole('button', { name: 'Wrap text' });
      await expect(wrap.locator('.dashicons-editor-break')).toHaveAttribute('aria-hidden', 'true');
      const note = cells(rows(grid).first()).last();
      const noWrapNote = cells(rows(noWrapGrid).first()).last();
      const noteName = await note.getAttribute('name');
      const original = await note.inputValue();
      const unwrappedHeight = (await note.boundingBox()).height;

      await expect(noWrapGrid.getByRole('button', { name: 'Wrap text' })).toHaveCount(0);
      await expect(historyAction(noWrapGrid, 'undo')).toBeVisible();
      await expect(historyAction(noWrapGrid, 'redo')).toBeVisible();
      await expect(noWrapNote).toHaveAttribute('type', 'text');
      await expect(noWrapNote).toHaveValue(original);
      expect((await noWrapNote.boundingBox()).height).toBe(unwrappedHeight);
      await expect(wrap).toHaveClass(/\bbutton-compact\b/);
      await expect(wrap).toHaveAttribute('aria-pressed', 'false');
      await wrap.focus();
      await wrap.press('Space');
      await expect(wrap).toHaveAttribute('aria-pressed', 'true');
      await expect(wrap).toBeFocused();
      await expect(otherWrap).toHaveAttribute('aria-pressed', 'false');
      await expect(note).toHaveJSProperty('tagName', 'TEXTAREA');
      await expect(note).toHaveAttribute('name', noteName);
      await expect(note).toHaveValue(original);
      await expectStaticCell(cells(rows(grid).first()).first(), 'North');
      await expect.poll(async () => (await note.boundingBox()).height).toBeGreaterThan(unwrappedHeight);
      await expect.poll(() => note.evaluate((cell) => cell.scrollHeight - cell.clientHeight)).toBeLessThanOrEqual(1);
      await expect(noWrapNote).toHaveAttribute('type', 'text');
      await expect(noWrapNote).toHaveValue(original);
      expect((await noWrapNote.boundingBox()).height).toBe(unwrappedHeight);
      await expect(comparison).toHaveScreenshot('data-grid-wrap-comparison-modern.png');

      const revised = original + ' Keep a copy of the count for next week.';
      await note.fill(revised);
      await wrap.click();
      await expect(wrap).toHaveAttribute('aria-pressed', 'false');
      await expect(note).toHaveValue(revised);
      await wrap.click();
      await expect(note).toHaveValue(revised);
      await action(grid, 'add-row').click();
      const addedNote = cells(rows(grid).last()).last();
      await expect(addedNote).toHaveJSProperty('tagName', 'TEXTAREA');
      await expect(addedNote).toBeFocused();
      await expect(addedNote).toHaveValue('');
      await addedNote.fill('Ready for review');
      await saveDraftAndReload(page, 'Data Grid wrap text');
      await expect(note).toHaveValue(revised);
      await expect(addedNote).toHaveValue('Ready for review');
      await expect(noWrapNote).toHaveValue(original);
      expect(errors, 'JavaScript errors on the page').toEqual([]);
    });

    test('shows the error count for saved invalid values before editing', async ({ page }) => {
      const errors = watchForErrors(page);
      await serveCssOverrides(page);
      await page.goto(INVALID_GRID_FIXTURE);

      const fixture = page.locator('#tr-grid-existing-errors');
      const grid = fixture.locator('.tr-data-grid');
      const entries = cells(rows(grid).first());
      await expect(entries.nth(1)).toHaveValue('a dozen');
      await expect(entries.nth(1)).toHaveAttribute('aria-invalid', 'true');
      await expect(entries.nth(1)).toHaveAccessibleDescription('Enter a number such as 12 or 12.5.');
      await expect(entries.nth(2)).toHaveValue('12.345');
      await expect(entries.nth(2)).toHaveAttribute('aria-invalid', 'true');
      await expect(entries.nth(2)).toHaveAccessibleDescription('Enter a USD amount with at most 2 decimal places.');
      const summary = grid.locator('.tr-data-grid-error-summary');
      await expect(summary).toBeVisible();
      await expect(summary).toHaveText('2 cells have errors.');
      await expect(fixture).toHaveScreenshot('data-grid-existing-errors-modern.png');
      expect(errors, 'JavaScript errors on the page').toEqual([]);
    });

    test('validates and saves typed columns with exact money amounts', async ({ page }) => {
      const errors = watchForErrors(page);
      await serveCssOverrides(page);
      await page.goto(TYPED_GRID_FIXTURE);

      const grid = page.locator('#tr-grid-typed-standalone .tr-data-grid');
      const entries = cells(rows(grid).first());
      const errorSummary = grid.locator('.tr-data-grid-error-summary');
      await expectGrid(grid, ['Item', 'Quantity', 'Price'], [['', '', '']]);
      await expect(columnType(grid, 0)).toHaveValue('text');
      await expect(columnType(grid, 1)).toHaveValue('number');
      await expect(columnType(grid, 2)).toHaveValue('money:USD');
      await expect(errorSummary).toBeHidden();

      const quantityHeading = headings(grid).nth(1);
      await quantityHeading.fill('Units available');
      await expectValidity(quantityHeading, true);
      await entries.first().fill('Pencils');
      await entries.nth(1).fill('a dozen');
      await expectValidity(entries.nth(1), false);
      await expect(entries.nth(1)).toHaveAccessibleDescription('Enter a number such as 12 or 12.5.');
      await expect(entries.nth(1)).toHaveValue('a dozen');
      await expect(errorSummary).toHaveText('1 cell has an error.');
      const addRowButton = await action(grid, 'add-row').boundingBox();
      expect((await errorSummary.boundingBox()).y).toBeGreaterThanOrEqual(addRowButton.y + addRowButton.height);
      await expect(page.locator('#tr-grid-no-row-additions .tr-data-grid-error-summary')).toBeHidden();
      await entries.nth(2).fill('12.345');
      await expect(errorSummary).toHaveText('2 cells have errors.');
      await expect(grid).toHaveScreenshot('data-grid-validation-summary-modern.png');
      await entries.nth(1).fill('12.5');
      await expectValidity(entries.nth(1), true);
      await expect(errorSummary).toHaveText('1 cell has an error.');

      await entries.nth(2).fill('9007199254740993.5');
      await expect(errorSummary).toBeHidden();
      await entries.nth(1).focus();
      await expectMoneyDisplay(entries.nth(2), '9007199254740993.5', 'USD');
      await entries.nth(1).blur();
      await expect(grid).toHaveScreenshot('data-grid-typed-money-modern.png');

      await action(grid, 'add-column').click();
      await expect(columnType(grid, 3)).toHaveValue('text');
      await headings(grid).last().fill('Yen estimate');
      await setColumnType(grid, 3, 'money:JPY');
      await entries.nth(3).fill('15.25');
      await expectValidity(entries.nth(3), false);
      await expect(entries.nth(3)).toHaveValue('15.25');
      await entries.nth(3).blur();
      const desktop = page.viewportSize();
      await page.setViewportSize({ width: 440, height: desktop.height });
      await grid.locator('.tr-data-grid-scroll').evaluate((viewport) => { viewport.scrollLeft = 0; });
      await expect.poll(() => entries.nth(3).evaluate((cell) => {
        const viewport = cell.closest('.tr-data-grid-scroll').getBoundingClientRect();
        return cell.getBoundingClientRect().left >= viewport.right;
      })).toBe(true);
      await expect(errorSummary).toBeVisible();
      await expect(errorSummary).toHaveText('1 cell has an error.');
      await page.setViewportSize(desktop);
      await entries.nth(3).fill('1500');
      await expectValidity(entries.nth(3), true);
      await expect(errorSummary).toBeHidden();

      await chooseAction(columns(grid).last(), 'column-left');
      await expect(columnType(grid, 2)).toHaveValue('money:JPY');
      await expect(columnType(grid, 3)).toHaveValue('money:USD');
      await expectMoneyDisplay(entries.nth(2), '1500', 'JPY');

      await saveDraftAndReload(page, 'Typed grid regression');
      await expectGrid(grid, ['Item', 'Units available', 'Yen estimate', 'Price'], [
        ['Pencils', '12.5', '1500', '9007199254740993.50'],
      ]);
      await expect(columnType(grid, 1)).toHaveValue('number');
      await expect(columnType(grid, 2)).toHaveValue('money:JPY');
      await expect(columnType(grid, 3)).toHaveValue('money:USD');
      await expectMoneyDisplay(entries.nth(3), '9007199254740993.50', 'USD');

      const submission = await page.locator('#post').evaluate((form) => {
        return Array.from(new FormData(form, form.querySelector('#save-post')));
      });
      const rowKey = await entries.nth(3).getAttribute('name');
      const form = new URLSearchParams(submission);
      const amounts = form.getAll(rowKey);
      expect(amounts).toHaveLength(4);
      form.delete(rowKey);
      amounts[3] = '12.345';
      for (const amount of amounts) {
        form.append(rowKey, amount);
      }
      const response = await page.request.post(new URL('/wp-admin/post.php', page.url()).href, {
        data: form.toString(),
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        maxRedirects: 0,
      });
      expect([302, 303]).toContain(response.status());
      await page.reload();
      await expect(entries.nth(3)).toHaveValue('9007199254740993.50');
      expect(errors, 'JavaScript errors on the page').toEqual([]);
    });

    test('undoes and redoes structural moves and restores deleted typed cells', async ({ page }) => {
      const errors = watchForErrors(page);
      await serveCssOverrides(page);
      await page.goto(TYPED_GRID_FIXTURE);

      const grid = page.locator('#tr-grid-typed-standalone .tr-data-grid');
      const undo = historyAction(grid, 'undo');
      const redo = historyAction(grid, 'redo');
      const firstEntry = cells(rows(grid).first());
      const originalHeadings = ['Item', 'Quantity', 'Price'];
      const movedHeadings = ['Item', 'Price', 'Quantity'];
      await expect(undo).toHaveAccessibleName('Undo grid change');
      await expect(redo).toHaveAccessibleName('Redo grid change');
      await firstEntry.nth(0).fill('Pencils');
      await firstEntry.nth(1).fill('12');
      await firstEntry.nth(2).fill('1.10');
      await expect(undo).toBeDisabled();
      await action(grid, 'add-row').click();
      const secondEntry = cells(rows(grid).last());
      await secondEntry.nth(0).fill('Folders');
      await secondEntry.nth(1).fill('8');
      await secondEntry.nth(2).fill('2.50');

      await chooseAction(columns(grid).last(), 'column-left');
      await expectGrid(grid, movedHeadings, [['Pencils', '1.10', '12'], ['Folders', '2.50', '8']]);
      await firstEntry.nth(1).fill('1.35');
      await undo.click();
      await expectGrid(grid, originalHeadings, [['Pencils', '12', '1.35'], ['Folders', '8', '2.50']]);
      await redo.click();
      await expectGrid(grid, movedHeadings, [['Pencils', '1.35', '12'], ['Folders', '2.50', '8']]);

      await chooseAction(rows(grid).last(), 'remove-row');
      await expectGrid(grid, movedHeadings, [['Pencils', '1.35', '12']]);
      await undo.click();
      await expectGrid(grid, movedHeadings, [['Pencils', '1.35', '12'], ['Folders', '2.50', '8']]);

      await chooseAction(columns(grid).nth(1), 'remove-column');
      await expectGrid(grid, ['Item', 'Quantity'], [['Pencils', '12'], ['Folders', '8']]);
      await historyOpen(grid).click();
      const dialog = historyDialog(page);
      await expect(historyEntry(dialog, 'Column B removed.').locator('.dashicons-no-alt')).toBeVisible();
      await page.keyboard.press('Escape');
      await expect(dialog).toBeHidden();
      const wrap = grid.getByRole('button', { name: 'Wrap text' });
      await wrap.click();
      await undo.click();
      await expectGrid(grid, movedHeadings, [['Pencils', '1.35', '12'], ['Folders', '2.50', '8']]);
      await expect(firstEntry.nth(1)).toHaveJSProperty('tagName', 'TEXTAREA');
      await expect(columnType(grid, 1)).toHaveValue('money:USD');
      await expectMoneyDisplay(firstEntry.nth(1), '1.35', 'USD');
      await firstEntry.nth(1).fill('1.55');
      await redo.click();
      await expectGrid(grid, ['Item', 'Quantity'], [['Pencils', '12'], ['Folders', '8']]);
      await wrap.click();
      await undo.click();
      await expect(firstEntry.nth(1)).toHaveJSProperty('tagName', 'INPUT');
      await expectGrid(grid, movedHeadings, [['Pencils', '1.55', '12'], ['Folders', '2.50', '8']]);
      expect(errors, 'JavaScript errors on the page').toEqual([]);
    });

    test('keeps typed Repeater grid selections independent from sibling grids and clones', async ({ page }) => {
      const errors = watchForErrors(page);
      await serveCssOverrides(page);
      await page.goto(TYPED_GRID_FIXTURE);

      const repeater = page.locator('#tr-grid-typed-nested .tr-repeater');
      const groups = repeater.locator(':scope > .tr-repeater-fields > .tr-repeater-group');
      const typed = (group) => group.locator('.tr-grid-typed-nested-field .tr-data-grid');
      const plain = (group) => group.locator('.tr-grid-typed-plain-field .tr-data-grid');

      await repeater.locator(':scope > .controls .tr-repeater-action-add').click();
      await expect(groups).toHaveCount(1);
      const original = groups.first();
      const typedGrid = typed(original);
      const plainGrid = plain(original);
      const validationMetadata = '[name$="[_tr_data_grid]"], [name$="[_tr_data_grid_constraints]"]';
      const originalTypeName = await columnType(typedGrid, 1).getAttribute('name');
      expect(originalTypeName).toMatch(/\[fixture_typed_nested\]\[column_types\]\[\]$/);
      await expect(typedGrid.locator(validationMetadata)).toHaveCount(0);
      await expectStaticCell(headings(typedGrid).first(), 'Service');
      await expect(cells(rows(typedGrid).first()).first()).toBeEditable();
      await expect(action(typedGrid, 'add-column')).toBeDisabled();
      await expect(columnType(typedGrid, 1)).toHaveValue('money:EUR');
      await expect(columnType(plainGrid, 0)).toHaveValue('text');

      await setColumnType(typedGrid, 1, 'money:JPY');
      await typedGrid.getByRole('button', { name: 'Wrap text' }).click();
      await expect(plainGrid.getByRole('button', { name: 'Wrap text' })).toHaveAttribute('aria-pressed', 'false');
      const amount = cells(rows(typedGrid).first()).last();
      await expect(amount).toHaveJSProperty('tagName', 'TEXTAREA');
      await cells(rows(typedGrid).first()).first().fill('Workshop');
      await amount.fill('1200');
      await cells(rows(plainGrid).first()).first().fill('Invoice pending');
      await expectMoneyDisplay(amount, '1200', 'JPY');
      await action(plainGrid, 'add-row').click();
      await historyAction(plainGrid, 'undo').click();
      await expect(historyAction(plainGrid, 'redo')).toBeEnabled();
      await expect(historyAction(typedGrid, 'redo')).toBeDisabled();

      const cloneButton = original.locator(':scope > .tr-repeater-controls .tr-repeater-clone');
      const canClone = await cloneButton.isVisible();
      if (canClone) {
        await cloneButton.click();
        await expect(groups).toHaveCount(2);
        const cloneGrid = typed(groups.nth(1));
        const clonedPlain = plain(groups.nth(1));
        await expect(historyAction(clonedPlain, 'undo')).toBeDisabled();
        await expect(historyAction(clonedPlain, 'redo')).toBeDisabled();
        await expect(historyAction(plainGrid, 'redo')).toBeEnabled();
        await expect(cloneGrid.locator(validationMetadata)).toHaveCount(0);
        await expect(columnType(cloneGrid, 1)).not.toHaveAttribute('name', originalTypeName);
        await expect(columnType(cloneGrid, 1)).toHaveValue('money:JPY');
        await expectMoneyDisplay(cells(rows(cloneGrid).first()).last(), '1200', 'JPY');
        await setColumnType(cloneGrid, 1, 'money:USD');
        await cells(rows(cloneGrid).first()).last().fill('5.2');
        await expect(columnType(typedGrid, 1)).toHaveValue('money:JPY');
      }

      await saveDraftAndReload(page, 'Typed Repeater regression');
      await expect(groups).toHaveCount(canClone ? 2 : 1);
      await expectGrid(typedGrid, ['Service', 'Amount'], [['Workshop', '1200']]);
      await expectGrid(plainGrid, ['Note'], [['Invoice pending']]);
      await expectStaticCell(headings(typedGrid).first(), 'Service');
      await expect(columnType(typedGrid, 1)).toHaveValue('money:JPY');
      await expect(columnType(plainGrid, 0)).toHaveValue('text');
      if (canClone) {
        const cloneGrid = typed(groups.nth(1));
        await expectGrid(cloneGrid, ['Service', 'Amount'], [['Workshop', '5.20']]);
        await expect(columnType(cloneGrid, 1)).toHaveValue('money:USD');
      }

      expect(errors, 'JavaScript errors on the page').toEqual([]);
    });
  });

  test.describe('data grids in nested repeaters and Matrix', () => {
    let pageErrors;
    test.beforeEach(({ page }) => {
      pageErrors = watchForErrors(page);
    });
    test.afterEach(() => {
      expect(pageErrors, 'JavaScript errors on the page').toEqual([]);
    });
    test.use({ storageState: path.join(env.authDir, 'modern.json') });

    test('validates an optional typed grid explicitly inside grouped nested repeaters', async ({ page }) => {
      await serveCssOverrides(page);
      await page.goto(DEEP_REPEATER_FIXTURE);

      const group = '#tr-grid-grouped-optional';
      const outer = page.locator(`${group} > .tr-control-section > .control > .tr-repeater`);
      const groups = (repeater) => repeater.locator(':scope > .tr-repeater-fields > .tr-repeater-group');
      const addGroup = (repeater) => repeater.locator(':scope > .controls .tr-repeater-action-add').click();
      await addGroup(outer);
      const inner = groups(outer).first().locator('.tr-repeater').first();
      await addGroup(inner);

      const entry = groups(inner).first();
      const title = entry.locator('input[name$="[fixture_optional_entry_title]"]');
      const grid = entry.locator('.tr-data-grid');
      const amount = cells(rows(grid).first()).last();
      const amountName = await amount.getAttribute('name');
      const titleName = await title.getAttribute('name');
      expect(amountName).toMatch(/^tr\[fixture_settings\]\[fixture_optional_groups\]\[\d+\]\[fixture_optional_entries\]\[\d+\]\[fixture_optional_grid\]\[rows\]\[0\]\[\]$/);
      await expect(grid.locator('[name$="[_tr_data_grid]"], [name$="[_tr_data_grid_constraints]"]')).toHaveCount(0);
      await title.fill('Cost estimate');
      await amount.fill('12.5');
      await saveDraftAndReload(page, 'Optional grid validation');
      await expect(amount).toHaveValue('12.50');

      const draftFields = async () => new URLSearchParams(await page.locator('#post').evaluate(
        (form) => Array.from(new FormData(form, form.querySelector('#save-post')))
      ));
      const submit = async (form) => {
        const response = await page.request.post(new URL('/wp-admin/post.php', page.url()).href, {
          data: form.toString(),
          headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
          maxRedirects: 0,
        });
        expect([302, 303]).toContain(response.status());
        await page.reload();
      };

      const invalid = await draftFields();
      const [item] = invalid.getAll(amountName);
      invalid.delete(amountName);
      invalid.append(amountName, item);
      invalid.append(amountName, '12.345');
      invalid.set(titleName, 'Invalid grid attempt');
      await submit(invalid);
      await expect(amount).toHaveValue('12.50');
      await expect(title).toHaveValue('Cost estimate');

      const omitted = await draftFields();
      const gridPrefix = amountName.split('[rows]')[0] + '[';
      for (const key of new Set(omitted.keys())) {
        if (key.startsWith(gridPrefix)) {
          omitted.delete(key);
        }
      }
      omitted.set(titleName, 'Amount omitted');
      await submit(omitted);
      await expect(title).toHaveValue('Amount omitted');
    });

    test('nested clones retain edits and independent history through a second generation', async ({ page }) => {
      await page.goto(DEEP_REPEATER_FIXTURE);
      const outer = page.locator('.tr-grid-deep-outer > .control > .tr-repeater');
      const parents = groupItems(outer);
      const inner = (index) => parents.nth(index).locator('.tr-grid-deep-inner > .control > .tr-repeater');
      const entry = (index, child) => groupItems(inner(index)).nth(child);
      const counts = (index, child) => entry(index, child).locator('.tr-grid-deep-counts .tr-data-grid');
      const notes = (index, child) => entry(index, child).locator('.tr-grid-deep-notes .tr-data-grid');
      await addGroup(outer);
      await addGroup(inner(0));
      const original = counts(0, 0);
      await pasteGrid(firstCell(original), '001\t0\n002\t7');
      await firstCell(notes(0, 0)).fill('Source');
      await duplicateGroup(parents.first());
      await duplicateGroup(entry(1, 0));
      const copy = counts(1, 1);
      const paths = new Set();
      const ids = new Set();
      for (const [parent, child] of [[0, 0], [1, 0], [1, 1]]) {
        const grid = counts(parent, child);
        paths.add(await expectDeepEntryNames(entry(parent, child), grid, notes(parent, child)));
        ids.add(await actionPanelId(columns(grid).first()));
        await expectGrid(grid, ['Item', 'Count'], [['001', '0'], ['002', '7']]);
      }
      expect(paths.size).toBe(3);
      expect(ids.size).toBe(3);
      await expect(historyAction(copy, 'undo')).toBeDisabled();
      await firstCell(copy).fill('New');
      await action(copy, 'add-row').click();
      await repeatInitialization(parents.nth(1));
      await repeatInitialization(entry(1, 1));
      await historyAction(copy, 'undo').click();
      await expect(rows(copy)).toHaveCount(2);
      await expect(historyAction(counts(1, 0), 'undo')).toBeDisabled();
      await expect(historyAction(original, 'undo')).toBeEnabled();
      await firstCell(notes(1, 0)).fill('Copy');
      await saveDraftAndReload(page, 'Second generation copies');
      await expectGrid(original, ['Item', 'Count'], [['001', '0'], ['002', '7']]);
      await expectGrid(copy, ['Item', 'Count'], [['New', '0'], ['002', '7']]);
      await expect(firstCell(notes(1, 0))).toHaveValue('Copy');
      await expect(firstCell(notes(1, 1))).toHaveValue('Source');
      await expect(outer.locator('.tr-repeater-group-template .tr-data-grid [name]')).toHaveCount(0);
    });

    test('nested typed grids keep inserted rows in order and discard removed values on a second save', async ({ page }) => {
      await page.goto(DEEP_REPEATER_FIXTURE);
      const outer = page.locator('#tr-grid-grouped-optional .tr-repeater').first();
      await addGroup(outer);
      const inner = groupItems(outer).first().locator('.tr-repeater').first();
      const entries = groupItems(inner);
      const grid = (index) => groupGrid(entries.nth(index));
      await addGroup(inner);
      await pasteGrid(firstCell(grid(0)), 'Keep\t0\nDiscard\t42');
      await duplicateGroup(entries.first());
      await firstCell(grid(1)).fill('Last');
      await entries.first().locator(':scope > .tr-repeater-insert').focus();
      await page.keyboard.press('Enter');
      await expect(entries).toHaveCount(3);
      await expectGrid(grid(1), ['Item', 'Amount'], [['', '']]);
      await pasteGrid(firstCell(grid(1)), 'Middle\t1.2');
      await saveDraftAndReload(page, 'Inserted typed rows');
      await expectGrid(grid(1), ['Item', 'Amount'], [['Middle', '1.20']]);
      await expectGrid(grid(2), ['Item', 'Amount'], [['Last', '0.00'], ['Discard', '42.00']]);
      await chooseAction(rows(grid(0)).last(), 'remove-row');
      page.once('dialog', (dialog) => dialog.accept());
      await entries.last().locator(':scope > .tr-repeater-controls .tr-repeater-remove').click();
      await expect(entries).toHaveCount(2);
      await saveDraftAndReload(page, 'Inserted typed rows');
      await expect(entries).toHaveCount(2);
      await expectGrid(grid(0), ['Item', 'Amount'], [['Keep', '0.00']]);
      await expectGrid(grid(1), ['Item', 'Amount'], [['Middle', '1.20']]);
    });

    test('Matrix initializes Ajax grids once and keeps nested templates dormant', async ({ page }) => {
      await page.goto(MATRIX_FIXTURE);
      const matrix = page.locator('.tr-matrix');
      const panels = groupItems(matrix);
      const add = matrix.locator('.tr-matrix-add-button');
      await add.click();
      const panel = panels.first();
      const stock = groupGrid(panel).first();
      const batches = panel.locator('.tr-repeater').first();
      await expect(historyAction(stock, 'undo')).toBeDisabled();
      await action(stock, 'add-column').click();
      await addGroup(batches);
      const batch = groupGrid(groupItems(batches).first());
      await action(batch, 'add-row').click();
      const stockMenu = await actionPanelId(columns(stock).first());
      expect(await actionPanelId(columns(batch).first())).not.toBe(stockMenu);
      await repeatInitialization(panel);
      await expect(batches.locator('.tr-repeater-group-template .tr-data-grid [name]')).toHaveCount(0);
      await expect(batches.locator('.tr-repeater-group-template [aria-controls]')).toHaveCount(0);
      await historyAction(batch, 'undo').click();
      await expect(rows(batch)).toHaveCount(1);
      await expect(columns(stock)).toHaveCount(3);
      await historyAction(stock, 'undo').click();
      await expect(columns(stock)).toHaveCount(2);
      await historyAction(batch, 'redo').click();
      await expect(rows(batch)).toHaveCount(2);
      await add.click();
      await expect(panels).toHaveCount(2);
      await expect(groupItems(panels.first().locator('.tr-repeater').first())).toHaveCount(0);
      await expect(historyAction(groupGrid(panels.first()).first(), 'undo')).toBeDisabled();
    });

    test('Matrix copies a populated panel and saves reordered grids under distinct component keys', async ({ page }) => {
      await page.goto(MATRIX_FIXTURE);
      const matrix = page.locator('.tr-matrix');
      const panels = groupItems(matrix);
      const stock = (index) => groupGrid(panels.nth(index)).first();
      const batches = (index) => panels.nth(index).locator('.tr-repeater').first();
      const batch = (index, entry) => groupGrid(groupItems(batches(index)).nth(entry));
      await matrix.locator('.tr-matrix-add-button').click();
      await firstCell(stock(0)).fill('Original');
      await addGroup(batches(0));
      await pasteGrid(firstCell(batch(0, 0)), 'Lot A\t0\nLot B\t12');
      await duplicateGroup(panels.first());
      await expect(panels).toHaveCount(2);
      await expectGrid(batch(1, 0), ['Lot', 'Units'], [['Lot A', '0'], ['Lot B', '12']]);
      await expect(historyAction(batch(1, 0), 'undo')).toBeDisabled();
      await firstCell(stock(1)).fill('Copy');
      await firstCell(batch(1, 0)).fill('Changed');
      await addGroup(batches(1));
      await firstCell(batch(1, 0)).fill('Fresh');
      const paths = [];
      for (const index of [0, 1]) {
        const name = await firstCell(stock(index)).getAttribute('name');
        expect(name).toMatch(/^tr\[stock_settings\]\[panels\]\[\d+\]\[tr_ui_grid_panel\]\[fixture_stock\]\[rows\]\[0\]\[\]$/);
        const prefix = name.split('[fixture_stock]')[0];
        paths.push(prefix);
        for (let entry = 0; entry <= index; entry++) {
          expect(await firstCell(batch(index, entry)).getAttribute('name')).toContain(prefix + '[fixture_batches]');
        }
      }
      expect(paths[0]).not.toBe(paths[1]);
      await panels.first().press('ArrowDown');
      await expect(firstCell(stock(0))).toHaveValue('Copy');
      await saveDraftAndReload(page, 'Copied inventory panels');
      await expect(panels).toHaveCount(2);
      await expect(firstCell(stock(0))).toHaveValue('Copy');
      await expect(firstCell(stock(1))).toHaveValue('Original');
      await expectGrid(batch(0, 0), ['Lot', 'Units'], [['Fresh', '']]);
      await expectGrid(batch(0, 1), ['Lot', 'Units'], [['Changed', '0'], ['Lot B', '12']]);
      await expectGrid(batch(1, 0), ['Lot', 'Units'], [['Lot A', '0'], ['Lot B', '12']]);
    });

    test('keeps multiple grids independent as nested groups are added, edited and saved', async ({ page }) => {
      await serveCssOverrides(page);
      await page.goto(DEEP_REPEATER_FIXTURE);

      const fieldGrid = (group, field) => group.locator(`.tr-grid-deep-${field} > .control > .tr-data-grid`);
      const outer = page.locator('.tr-grid-deep-outer > .control > .tr-repeater');
      const outerGroups = groupItems(outer);
      const templates = outer.locator('.tr-repeater-group-template .tr-data-grid input');
      const expectDormantTemplates = async () => {
        await expect(outer.locator('.tr-repeater-group-template .tr-data-grid input[name]')).toHaveCount(0);
        await expect(outer.locator('.tr-repeater-group-template .tr-data-grid [data-tr-grid-toggle][aria-controls]')).toHaveCount(0);
      };
      await expect(outerGroups).toHaveCount(0);
      await expect(templates.first()).toHaveAttribute('data-tr-name', /\{\{/);
      await expectDormantTemplates();

      await addGroup(outer);
      await expect(outerGroups).toHaveCount(1);
      const outerGroup = outerGroups.first();
      await outerGroup.locator('input[name$="[fixture_deep_group_title]"]').fill('Workshop');
      const inventory = fieldGrid(outerGroup, 'inventory');
      const capacity = fieldGrid(outerGroup, 'capacity');
      await expectGrid(inventory, ['SKU', 'Stock'], [['', '']]);
      await expectGrid(capacity, ['', ''], [['', '']]);
      await cells(rows(inventory).first()).first().fill('S-12');

      const inner = outerGroup.locator('.tr-grid-deep-inner > .control > .tr-repeater');
      const innerGroups = groupItems(inner);
      await expect(innerGroups).toHaveCount(0);
      await addGroup(inner);
      await expect(innerGroups).toHaveCount(1);
      const source = innerGroups.first();
      await source.locator('input[name$="[fixture_deep_entry_title]"]').fill('Workbench');
      const counts = fieldGrid(source, 'counts');
      const notes = fieldGrid(source, 'notes');
      const originalPrefix = await expectDeepEntryNames(source, counts, notes);
      await expectDormantTemplates();
      await expectGrid(counts, ['Item', 'Count'], [['', '']]);
      await expectGrid(notes, ['Date', 'Note'], [['', '']]);
      await cells(rows(counts).first()).first().fill('Screws');
      await cells(rows(notes).first()).last().fill('Check stock');

      await action(counts, 'add-row').click();
      await expect(rows(counts)).toHaveCount(2);
      await cells(rows(counts).last()).first().fill('Nails');
      await chooseAction(rows(counts).last(), 'row-up');
      await expectGrid(counts, ['Item', 'Count'], [['Nails', ''], ['Screws', '']]);
      await expectGrid(notes, ['Date', 'Note'], [['', 'Check stock']]);
      await expectGrid(inventory, ['SKU', 'Stock'], [['S-12', '']]);
      await expectGrid(capacity, ['', ''], [['', '']]);

      const cloneButton = source.locator(':scope > .tr-repeater-controls .tr-repeater-clone');
      const canClone = await cloneButton.isVisible();
      if (canClone) {
        await cloneButton.click();
        await expect(innerGroups).toHaveCount(2);
        const clone = innerGroups.nth(1);
        const cloneCounts = fieldGrid(clone, 'counts');
        const cloneNotes = fieldGrid(clone, 'notes');
        await expectGrid(cloneCounts, ['Item', 'Count'], [['Nails', ''], ['Screws', '']]);
        await expectGrid(cloneNotes, ['Date', 'Note'], [['', 'Check stock']]);
        expect(await expectDeepEntryNames(clone, cloneCounts, cloneNotes)).not.toBe(originalPrefix);
        await clone.locator('input[name$="[fixture_deep_entry_title]"]').fill('Workbench copy');
        await headings(cloneNotes).last().fill('Reminder');
        await expectGrid(notes, ['Date', 'Note'], [['', 'Check stock']]);
      }

      await saveDraftAndReload(page, 'Independent grid entries');
      await expect(outerGroups).toHaveCount(1);
      await expect(innerGroups).toHaveCount(canClone ? 2 : 1);
      await expectGrid(inventory, ['SKU', 'Stock'], [['S-12', '']]);
      await expectGrid(capacity, ['', ''], [['', '']]);
      await expectGrid(counts, ['Item', 'Count'], [['Nails', ''], ['Screws', '']]);
      await expectGrid(notes, ['Date', 'Note'], [['', 'Check stock']]);
      await expectDormantTemplates();
      if (canClone) {
        const clone = innerGroups.nth(1);
        await expectGrid(fieldGrid(clone, 'counts'), ['Item', 'Count'], [['Nails', ''], ['Screws', '']]);
        await expectGrid(fieldGrid(clone, 'notes'), ['Date', 'Reminder'], [['', 'Check stock']]);
      }

      await addGroup(inner);
      await expect(innerGroups).toHaveCount(canClone ? 3 : 2);
      const fresh = innerGroups.first();
      const freshCounts = fieldGrid(fresh, 'counts');
      const freshNotes = fieldGrid(fresh, 'notes');
      expect(await expectDeepEntryNames(fresh, freshCounts, freshNotes)).not.toBe(originalPrefix);
      await expectGrid(freshCounts, ['Item', 'Count'], [['', '']]);
      await expectGrid(freshNotes, ['Date', 'Note'], [['', '']]);
      await action(freshNotes, 'add-column').click();
      await expectGrid(freshNotes, ['Date', 'Note', ''], [['', '', '']]);
      await expectGrid(freshCounts, ['Item', 'Count'], [['', '']]);
      await expectGrid(fieldGrid(innerGroups.nth(1), 'notes'), ['Date', 'Note'], [['', 'Check stock']]);
      await expectDormantTemplates();
    });
  });
}
