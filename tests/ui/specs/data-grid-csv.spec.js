const path = require('path');
const { test, expect } = require('@playwright/test');
const env = require('../env');
const { watchForErrors } = require('../helpers');

const FIXTURE = '/wp-admin/post-new.php?post_type=tr_ui_grid_csv&tr_dev_tools=off';
const importSelector = '[data-tr-grid-csv-import]';
const row = (grid, index) => grid.locator('.tr-data-grid-row').nth(index).locator('.tr-data-grid-value');
const payload = (grid) => grid.locator('.tr-data-grid-csv-value');
const usage = (grid, axis) => grid.locator(`[data-tr-grid-usage="${axis}"]`);

test.use({ storageState: path.join(env.authDir, 'modern.json') });

async function openImport(page, grid) {
  await grid.locator(importSelector).click();
  return page.getByRole('dialog', { name: 'Import CSV or TSV' });
}

async function selectFile(dialog, name, contents) {
  await dialog.locator('input[type="file"]').setInputFiles({
    name,
    mimeType: name.endsWith('.tsv') ? 'text/tab-separated-values' : 'text/csv',
    buffer: Buffer.from(contents),
  });
}

async function saveDraft(page, title) {
  await page.locator('#title').fill(title);
  await Promise.all([
    page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
    page.locator('#save-post').click(),
  ]);
  await expect(page).toHaveURL(/\/wp-admin\/post\.php\?post=\d+/);
  await page.reload();
  await expect(page.locator('#title')).toHaveValue(title);
}

test('keeps the import actions reachable with a preview in a short viewport', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 440 });
  await page.goto(FIXTURE);
  const grid = page.locator('#tr-grid-csv-standalone .tr-data-grid');
  const trigger = grid.locator(importSelector);
  await trigger.press('Enter');
  const dialog = page.getByRole('dialog', { name: 'Import CSV or TSV' });
  const replace = dialog.getByRole('button', { name: 'Replace grid' });

  await expect(dialog.getByLabel('Spreadsheet file')).toBeFocused();
  await expect(dialog).toHaveAccessibleDescription(/Preview a UTF-8 CSV or TSV file/);
  await expect(replace).toBeDisabled();
  await selectFile(dialog, 'stock.csv', ['Item,Quantity', '001,12', '002,8', '003,30', '004,16'].join('\n'));
  await expect(dialog.getByRole('region', { name: 'Preview' }).getByRole('table')).toContainText('004');
  await expect(replace).toBeEnabled();
  await expect(replace).toBeInViewport({ ratio: 1 });

  await page.keyboard.press('Escape');
  await expect(dialog).toBeHidden();
  await expect(trigger).toBeFocused();
  await expect(row(grid, 0).first()).toHaveValue('Item');
});

test('shows CSV capacity and refreshes it through grid history and import', async ({ page }) => {
  const errors = watchForErrors(page);
  await page.goto(FIXTURE);
  const grid = page.locator('#tr-grid-csv-standalone .tr-data-grid');
  const addRow = grid.getByRole('button', { name: 'Add row', exact: true });
  const addColumn = grid.getByRole('button', { name: 'Add column', exact: true });
  const redo = grid.getByRole('button', { name: 'Redo grid change' });
  const undoRedo = grid.getByRole('group', { name: 'Undo and redo' });
  const history = grid.getByRole('button', { name: 'History', exact: true });

  await expect(addRow).toHaveAccessibleDescription('2 of 50 rows');
  await expect(addColumn).toHaveAccessibleDescription('2 of 20 columns');
  await addRow.click();
  await addColumn.click();
  await expect(undoRedo.getByRole('button')).toHaveCount(2);
  await expect(history).toBeEnabled();
  await expect(usage(grid, 'rows')).toHaveText('3 of 50 rows');
  await expect(usage(grid, 'columns')).toHaveText('3 of 20 columns');
  await grid.getByRole('button', { name: 'Undo grid change' }).click();
  await expect(usage(grid, 'columns')).toHaveText('2 of 20 columns');
  await redo.click();
  await expect(usage(grid, 'columns')).toHaveText('3 of 20 columns');
  await expect(grid).toHaveScreenshot('data-grid-csv-capacity-modern.png');

  const importButton = grid.getByRole('button', { name: 'Import CSV', exact: true });
  await expect(importButton.locator('.dashicons-upload')).toHaveAttribute('aria-hidden', 'true');
  const dialog = await openImport(page, grid);
  const records = Array.from({ length: 50 }, (_, index) => `${index},Value`).join('\n');
  await selectFile(dialog, 'oversized.csv', `${records}\n50,Value`);
  await expect(dialog.getByRole('status')).toContainText('more than 50 rows');
  await expect(dialog.getByRole('button', { name: 'Replace grid' })).toBeDisabled();
  await selectFile(dialog, 'fits.csv', records);
  await dialog.getByRole('button', { name: 'Replace grid' }).click();
  await expect(usage(grid, 'rows')).toHaveText('50 of 50 rows');
  await expect(usage(grid, 'columns')).toHaveText('2 of 20 columns');
  await addRow.click();
  await expect(grid.locator('.tr-data-grid-status')).toContainText('reached its size limit');
  await expect(usage(grid, 'rows')).toHaveText('50 of 50 rows');
  expect(errors).toEqual([]);
});

test('imports CSV into an ordinary grid and saves the matrix as post metadata', async ({ page }) => {
  const errors = watchForErrors(page);
  await page.goto(FIXTURE);
  const grid = page.locator('#tr-grid-csv-import-only .tr-data-grid');
  const dialog = await openImport(page, grid);
  await selectFile(dialog, 'stock.csv', 'Item,Quantity,Notes\n001,12,"East, West"\n002,8,South\n');
  await expect(dialog.getByRole('table')).toContainText('East, West');
  await dialog.getByRole('button', { name: 'Replace grid' }).click();

  await expect(row(grid, 1).first()).toHaveValue('001');
  await expect(row(grid, 2).nth(2)).toHaveValue('South');
  await expect(row(grid, 1).first()).toHaveAttribute('name', 'tr[database_inventory][rows][0][]');
  await expect(grid.locator('.tr-data-grid-column-type').nth(1)).toHaveValue('number');
  await expect(payload(grid)).toHaveCount(0);

  await saveDraft(page, 'Imported grid in post metadata');
  await expect(row(grid, 1).first()).toHaveValue('001');
  await expect(row(grid, 1).nth(2)).toHaveValue('East, West');
  await expect(row(grid, 2).nth(1)).toHaveValue('8');
  await expect(grid.locator('[data-tr-grid-csv-download], [data-tr-grid-csv-revisions]')).toHaveCount(0);
  expect(errors).toEqual([]);
});

test('serves CSV bytes, bare JSON previews and HTTP errors through the download handler', async ({ browser, page }) => {
  await page.goto(FIXTURE);
  const grid = page.locator('#tr-grid-csv-standalone .tr-data-grid');
  const dialog = await openImport(page, grid);
  await selectFile(dialog, 'value.csv', '123\n');
  await dialog.getByRole('button', { name: 'Replace grid' }).click();
  await saveDraft(page, 'CSV Grid HTTP response');

  const url = await grid.locator('[data-tr-grid-csv-download]').getAttribute('href');
  const attachment = await page.request.get(url);
  expect(attachment.status()).toBe(200);
  expect(attachment.headers()['content-type']).toBe('text/csv; charset=UTF-8');
  expect(attachment.headers()['content-disposition']).toMatch(/^attachment; filename=".+\.csv"$/);
  expect(attachment.headers()['cache-control']).toContain('no-store');
  expect(attachment.headers()['x-content-type-options']).toBe('nosniff');
  expect(await attachment.body()).toEqual(Buffer.from('123\n\n'));

  const previewUrl = new URL(url);
  previewUrl.searchParams.set('preview', '1');
  const preview = await page.request.get(previewUrl.href);
  expect(preview.status()).toBe(200);
  expect(preview.headers()['content-type']).toContain('application/json');
  expect(preview.headers()['content-disposition']).toBeUndefined();
  expect(preview.headers()['cache-control']).toContain('no-store');
  expect(preview.headers()['x-content-type-options']).toBe('nosniff');
  expect(await preview.json()).toEqual({ columns: ['123'], rows: [['']] });

  const missingUrl = new URL(previewUrl);
  missingUrl.searchParams.set('revision', '20000101T000000000000Z-000000000000');
  const missing = await page.request.get(missingUrl.href, { headers: { Accept: 'application/json' } });
  expect(missing.status()).toBe(404);
  expect(missing.headers()['content-disposition']).toBeUndefined();
  expect((await missing.json()).message).toBe('The CSV file is unavailable.');

  const malformedUrl = new URL(url);
  malformedUrl.searchParams.delete('grid');
  malformedUrl.searchParams.set('grid[]', 'invalid');
  expect((await page.request.get(malformedUrl.href)).status()).toBe(400);

  const untrustedUrl = new URL(url);
  untrustedUrl.searchParams.set('grid', 'invalid');
  expect((await page.request.get(untrustedUrl.href)).status()).toBe(403);

  const guest = await browser.newContext({ storageState: { cookies: [], origins: [] } });
  try {
    const forbidden = await guest.request.get(url, { maxRedirects: 0 });
    expect(forbidden.status()).toBe(400);
    expect(forbidden.headers()['content-disposition']).toBeUndefined();
  } finally {
    await guest.close();
  }
});

test('imports quoted CSV, saves revisions and stages an earlier revision for save', async ({ browser, page }) => {
  const errors = watchForErrors(page);
  await page.goto(FIXTURE);

  const grid = page.locator('#tr-grid-csv-standalone .tr-data-grid');
  const dialog = await openImport(page, grid);
  await selectFile(dialog, 'invalid.csv', 'Code,Name\n001,"two\nlines"\n');
  await expect(dialog.getByRole('status')).toContainText('single-line');
  await expect(dialog.getByRole('button', { name: 'Replace grid' })).toBeDisabled();

  await selectFile(dialog, 'inventory.csv', '\uFEFFCode,Name,Notes\r\n001,"A, ""quoted""",\r\n');
  await expect(dialog.getByRole('status')).toHaveText('File ready to import.');
  await expect(dialog.getByRole('table')).toContainText('A, "quoted"');
  await expect(dialog).toHaveScreenshot('data-grid-csv-import-modern.png');
  await dialog.getByRole('button', { name: 'Replace grid' }).click();
  await expect(dialog).toBeHidden();
  await expect(row(grid, 1).nth(0)).toHaveValue('001');
  await expect(row(grid, 1).nth(1)).toHaveValue('A, "quoted"');
  await expect(row(grid, 1).nth(2)).toHaveValue('');
  await expect(grid.locator('.tr-data-grid-value[name], .tr-data-grid-column-type[name]')).toHaveCount(0);
  await expect(payload(grid)).toHaveValue(JSON.stringify({
    columns: ['Code', 'Name', 'Notes'],
    rows: [['001', 'A, "quoted"', '']],
  }));

  await saveDraft(page, 'CSV Grid revisions');
  await expect(row(grid, 1).nth(0)).toHaveValue('001');
  await expect(row(grid, 1).nth(1)).toHaveValue('A, "quoted"');

  const download = grid.getByRole('link', { name: 'Download CSV', exact: true });
  await expect(download).toBeVisible();
  await expect(download).toHaveCSS('min-height', '32px');
  await expect(download.locator('.dashicons-download')).toHaveAttribute('aria-hidden', 'true');
  const url = await download.getAttribute('href');
  const response = await page.request.get(url);
  expect(response.ok()).toBeTruthy();
  const filename = response.headers()['content-disposition'].match(/^attachment; filename="([a-z0-9.-]+)"$/)[1];
  expect(await response.text()).toContain('001,"A, ""quoted""",');
  const guest = await browser.newContext({
    baseURL: env.baseURL,
    ignoreHTTPSErrors: true,
    storageState: { cookies: [], origins: [] },
  });
  try {
    const rejected = await guest.request.get(url, { maxRedirects: 0 });
    expect([302, 400, 403]).toContain(rejected.status());
    const direct = await guest.request.get(`/storage/data-grids/site-1/${filename}`);
    expect([403, 404]).toContain(direct.status());
  } finally {
    await guest.close();
  }

  await row(grid, 1).nth(0).fill('002');
  await saveDraft(page, 'CSV Grid revisions');
  await expect(row(grid, 1).nth(0)).toHaveValue('002');

  await grid.locator('button[data-tr-grid-csv-revisions]').click();
  const revisions = page.getByRole('dialog', { name: 'Saved revisions' });
  const choices = revisions.locator('.tr-data-grid-csv-revisions button');
  await expect(choices.first()).toBeVisible();
  await expect(choices.first()).toHaveCSS('min-height', '32px');
  await expect(revisions.getByRole('button', { name: 'Apply revision' })).toHaveCSS('min-height', '32px');
  for (const choice of await choices.all()) {
    await choice.click();
    await expect(revisions.getByRole('status')).toHaveText('Revision ready to apply.');
    if (await revisions.getByRole('cell', { name: '001', exact: true }).count()) {
      break;
    }
  }
  await expect(revisions.getByRole('cell', { name: '001', exact: true })).toBeVisible();
  const timestamps = revisions.locator('time');
  await expect(timestamps.first()).toHaveAttribute('datetime', /^\d{4}-\d{2}-\d{2}T/);
  await timestamps.evaluateAll((items) => {
    // Keep the screenshot independent of the clock and of the timestamp text width.
    for (const item of items) item.textContent = 'Jun 15, 2026, 12:00 PM';
  });
  await expect(revisions).toHaveScreenshot('data-grid-csv-revisions-modern.png');
  await revisions.getByRole('button', { name: 'Apply revision' }).click();
  await expect(row(grid, 1).nth(0)).toHaveValue('001');
  await saveDraft(page, 'CSV Grid revisions');
  await expect(row(grid, 1).nth(0)).toHaveValue('001');
  expect(errors).toEqual([]);
});

test('keeps imported TSV values with Repeater rows across reorder and save', async ({ page }) => {
  const errors = watchForErrors(page);
  await page.goto(FIXTURE);
  const repeater = page.locator('#tr-grid-csv-repeater .tr-repeater').first();
  const groups = repeater.locator(':scope > .tr-repeater-fields > .tr-repeater-group');
  const add = repeater.locator(':scope > .controls .tr-repeater-action-add');
  const name = (group) => group.locator('input[name$="[name]"]');
  const inner = (group) => group.locator('.tr-repeater').first();
  const addEntry = (group) => inner(group).locator(':scope > .controls .tr-repeater-action-add').click();
  const nestedGrid = (group) => inner(group).locator(':scope > .tr-repeater-fields .tr-data-grid');

  await add.click();
  await addEntry(groups.first());
  await name(groups.first()).fill('North');
  const north = nestedGrid(groups.first());
  await expect(usage(north, 'rows')).toHaveText('2 of 3 rows');
  await expect(usage(north, 'columns')).toHaveText('2 of 4 columns');
  const dialog = await openImport(page, north);
  await dialog.getByLabel('Separator').selectOption('\t');
  await selectFile(dialog, 'north.tsv', 'Code\tNotes\n003\t"East, West"\n');
  await expect(dialog.getByRole('table')).toContainText('East, West');
  await dialog.getByRole('button', { name: 'Replace grid' }).click();
  await expect(row(north, 1).first()).toHaveValue('003');

  await add.click();
  await addEntry(groups.first());
  await name(groups.first()).fill('South');
  await row(nestedGrid(groups.first()), 1).first().fill('004');
  const southPath = await payload(nestedGrid(groups.first())).getAttribute('name');
  const northPath = await payload(nestedGrid(groups.nth(1))).getAttribute('name');
  expect(southPath).not.toBe(northPath);

  await groups.first().press('ArrowDown');
  await expect(name(groups.first())).toHaveValue('North');
  await expect(payload(nestedGrid(groups.first()))).toHaveAttribute('name', northPath);
  await expect(payload(nestedGrid(groups.nth(1)))).toHaveAttribute('name', southPath);

  await saveDraft(page, 'CSV Grid repeaters');
  await expect(name(groups.first())).toHaveValue('North');
  await expect(row(nestedGrid(groups.first()), 1).first()).toHaveValue('003');
  await expect(row(nestedGrid(groups.first()), 1).nth(1)).toHaveValue('East, West');
  await expect(usage(nestedGrid(groups.first()), 'rows')).toHaveText('2 of 3 rows');
  await expect(name(groups.nth(1))).toHaveValue('South');
  await expect(row(nestedGrid(groups.nth(1)), 1).first()).toHaveValue('004');

  const clone = groups.first().locator(':scope > .tr-repeater-controls .tr-repeater-clone');
  if (await clone.isVisible()) {
    await clone.click();
    await expect(groups).toHaveCount(3);
    await name(groups.nth(1)).fill('North copy');
    await expect(row(nestedGrid(groups.nth(1)), 1).first()).toHaveValue('003');
    await expect(nestedGrid(groups.nth(1)).locator('button[data-tr-grid-csv-revisions]')).toBeHidden();
    await row(nestedGrid(groups.nth(1)), 1).first().fill('005');
    await saveDraft(page, 'CSV Grid repeaters');
    await expect(row(nestedGrid(groups.first()), 1).first()).toHaveValue('003');
    await expect(row(nestedGrid(groups.nth(1)), 1).first()).toHaveValue('005');
  }
  expect(errors).toEqual([]);
});

test('refreshes an options grid after each Ajax save', async ({ page }) => {
  const errors = watchForErrors(page);
  await page.goto('/wp-admin/tools.php?page=tr-ui-csv-options');
  const grid = page.locator('#tr-grid-csv-options .tr-data-grid');
  const save = page.getByRole('button', { name: 'Save CSV options' });

  for (const value of ['First', 'Second']) {
    await row(grid, 1).first().fill(value);
    await Promise.all([page.waitForNavigation({ waitUntil: 'domcontentloaded' }), save.click()]);
    await expect(row(grid, 1).first()).toHaveValue(value);
    await expect(grid.locator('[data-tr-grid-csv-download]')).toBeVisible();
  }
  expect(errors).toEqual([]);
});
