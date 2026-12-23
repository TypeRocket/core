const path = require('path');
const { test, expect } = require('@playwright/test');
const env = require('../env');
const { clipAround, watchForErrors } = require('../helpers');

const fixture = '/wp-admin/admin.php?page=trcoreui_buttons&tr_dev_tools=off';
const compactSize = 32;

test.use({ storageState: path.join(env.authDir, 'modern.json') });

async function expectCompactControls(scope, selectors) {
  for (const selector of selectors) {
    const controls = scope.locator(`${selector}:visible`);
    await expect(controls.first(), selector).toBeVisible();
    for (const control of await controls.all()) {
      await expect.poll(async () => (await control.boundingBox())?.height, {
        message: `${selector} uses the compact field height`,
      }).toBe(compactSize);
    }
  }
}

async function expectAlignedRow(row, selectors, minimumGap = 4) {
  const boxes = await Promise.all(selectors.map((selector) => row.locator(selector).boundingBox()));
  for (let i = 1; i < boxes.length; i++) {
    const previous = boxes[i - 1];
    const current = boxes[i];
    expect(Math.abs(previous.y + previous.height / 2 - current.y - current.height / 2)).toBeLessThanOrEqual(1);
    expect(current.x - previous.x - previous.width).toBeGreaterThanOrEqual(minimumGap);
  }
}

async function expectCompactFileButton(input) {
  await expect.poll(() => input.evaluate((field) => {
    const style = getComputedStyle(field, '::file-selector-button');
    return Math.max(parseFloat(style.height) || 0, parseFloat(style.minHeight) || 0);
  })).toBe(compactSize);
}

async function expectFieldButtonIcon(button, label, glyph) {
  await expect(button).toHaveAccessibleName(label);
  await expect(button).toHaveCSS('display', /^(inline-)?flex$/);
  const icon = button.locator(`:scope > .dashicons-${glyph}`);
  await expect(icon).toBeVisible();
  await expect(icon).toHaveAttribute('aria-hidden', 'true');
  await expect(icon).toHaveCSS('font-size', '16px');
  await expect(icon).toHaveCSS('line-height', '16px');
  expect(await icon.evaluate((element) => getComputedStyle(element, '::before').content)).not.toBe('none');

  const [mark, text] = await Promise.all([
    icon.boundingBox(),
    button.locator(':scope > .tr-field-button-label').boundingBox(),
  ]);
  expect(Math.abs(mark.y + mark.height / 2 - text.y - text.height / 2)).toBeLessThanOrEqual(1);
  expect(text.x - mark.x - mark.width).toBeCloseTo(4, 0);
}

test('matches single-line controls to compact buttons and aligns action rows', async ({ page }) => {
  const errors = watchForErrors(page);
  await page.goto(fixture);

  const fields = page.locator('#fixture-compact-inputs');
  await expectCompactControls(fields, [
    'input[type="text"]:not(.chosen-container input)',
    'input[type="email"]',
    'input[type="url"]',
    'input[type="tel" i]',
    'input[type="password"]',
    'input[type="number"]',
    'input[type="date"]',
    'input[type="time"]',
    'input[type="datetime-local"]',
    'select[name="tr[compact_native_select]"]',
    '.chosen-single',
  ]);
  const multiple = fields.locator('.chosen-choices');
  await expect.poll(async () => (await multiple.boundingBox())?.height).toBeGreaterThanOrEqual(compactSize);
  await expect(fields.locator('textarea')).toHaveCSS('min-height', '120px');
  await expect(fields).toHaveScreenshot('compact-inputs-and-selects-modern.png');

  await expectCompactControls(page.locator('#fixture-button-media'), ['input[type="file"]']);
  await expectCompactControls(page.locator('#fixture-button-lists'), ['.tr-search-input']);
  await expectCompactControls(page.locator('#fixture-button-pickers'), ['.tr-date-picker']);

  const matrix = page.locator('#fixture-button-components .tr-matrix-controls');
  const repeater = page.locator('#fixture-button-lists .tr-repeater > .controls');
  const matrixControls = ['.matrix-select', '.tr-matrix-add-button', '.tr-repeater-action-flip'];
  const repeaterControls = ['.tr-repeater-action-add', '.tr-repeater-action-flip'];
  await expectCompactControls(matrix, matrixControls);
  await expectAlignedRow(matrix, matrixControls);
  await expectAlignedRow(repeater, repeaterControls);
  const matrixRows = matrix.locator('..').locator('.tr-matrix-fields > .tr-repeater-group');
  const originalRows = await matrixRows.count();
  await matrix.locator('.tr-matrix-add-button').click();
  await expect(matrixRows).toHaveCount(originalRows + 1);

  await page.setViewportSize({ width: 320, height: 900 });
  await expect.poll(async () => (await multiple.boundingBox())?.height).toBeGreaterThan(compactSize);
  const row = await matrix.boundingBox();
  const buttons = await Promise.all([
    matrix.locator('.matrix-select').boundingBox(),
    matrix.locator('.tr-matrix-add-button').boundingBox(),
    matrix.locator('.button-group').boundingBox(),
  ]);
  const [first, ...rest] = buttons;
  expect(rest.some((button) => button.y >= first.y + first.height)).toBe(true);
  for (const button of buttons) {
    expect(button.x).toBeGreaterThanOrEqual(row.x - 1);
    expect(button.x + button.width).toBeLessThanOrEqual(row.x + row.width + 1);
  }
  await expectFieldButtonIcon(matrix.locator('.tr-matrix-add-button'), 'Add New', 'plus-alt2');
  await expectAlignedRow(matrix, ['.tr-repeater-action-flip', '.tr-repeater-action-collapse', '.tr-repeater-action-clear'], -1);
  await expect(matrix).toHaveScreenshot('compact-matrix-controls-narrow-modern.png');
  expect(errors).toEqual([]);
});

test('keeps the compact Chosen layout scoped to TypeRocket selects', async ({ page }) => {
  await page.goto(fixture);
  await page.evaluate(() => {
    const controls = document.createElement('div');
    controls.id = 'unrelated-chosen-controls';
    controls.innerHTML = '<select><option>One</option></select><select multiple><option>Two</option></select>';
    document.querySelector('#wpbody-content').append(controls);
    window.jQuery(controls).find('select').chosen();
  });

  const other = page.locator('#unrelated-chosen-controls');
  await expect(other.locator('.chosen-single')).toHaveCSS('min-height', '26px');
  await expect(other.locator('.chosen-choices')).toHaveCSS('display', 'block');
});

test('uses compact sizes across Core field controls and the default size for submit', async ({ page }) => {
  const errors = watchForErrors(page);
  await page.clock.setFixedTime(new Date('2026-12-17T17:00:00Z'));
  await page.goto(fixture);

  const media = page.locator('#fixture-button-media');
  await expectCompactControls(media, [
    '.tr-image-picker-button',
    '.tr-image-picker-clear',
    '.tr-file-picker-button',
    '.tr-file-picker-clear',
  ]);
  await expectFieldButtonIcon(media.locator('.tr-image-picker-button'), 'Insert Image', 'format-image');
  await expectFieldButtonIcon(media.locator('.tr-image-picker-clear'), 'Clear', 'no-alt');
  await expectFieldButtonIcon(media.locator('.tr-file-picker-button'), 'Insert File', 'media-default');
  await expectFieldButtonIcon(media.locator('.tr-file-picker-clear'), 'Clear', 'no-alt');
  await expectCompactFileButton(media.locator('input[type="file"]'));
  await expect(media).toHaveScreenshot('media-buttons-modern.png');
  await media.locator('.tr-image-picker-button').click();
  await page.evaluate(() => {
    const picker = wp.media.frames.image_frame;
    const url = new URL('/wp-includes/images/media/default.svg', location.href).href;
    const attachment = new wp.media.model.Attachment({
      id: 1,
      sizes: { thumbnail: { url, width: 48, height: 64 } },
    });
    picker.state().get('selection').reset([attachment]);
    picker.trigger('select');
    picker.close();
  });
  await expectCompactControls(media, ['.tr-image-edit']);
  await expect(media.getByRole('link', { name: 'Edit', exact: true })).toHaveClass(/\bdashicons-edit\b/);
  const thumbnail = media.locator('.tr-image-picker-placeholder img');
  await expect(thumbnail).toBeVisible();
  const square = await media.locator('.tr-image-single').boundingBox();
  const icon = await thumbnail.boundingBox();
  expect(square.width).toBe(150);
  expect(square.height).toBe(150);
  expect(icon.width).toBe(48);
  expect(icon.x + icon.width / 2).toBeCloseTo(square.x + square.width / 2);
  expect(icon.y + icon.height / 2).toBeCloseTo(square.y + square.height / 2);
  const actions = await media.locator('.tr-image-actions').boundingBox();
  expect(actions.x + actions.width).toBeLessThan(square.x + square.width);
  await expect(media).toHaveScreenshot('media-edit-button-modern.png');

  const lists = page.locator('#fixture-button-lists');
  await expectCompactControls(lists, [
    '.tr-items-prepend',
    '.tr-items-append',
    '.tr-items-list-clear',
    '.tr-items-list-item-remove',
    '.tr-search-chosen-item-remove',
    '.tr-repeater-action-add',
    '.tr-repeater-action-add-append',
    '.tr-repeater-action-flip',
    '.tr-repeater-action-collapse',
    '.tr-repeater-action-clear',
    '.tr-repeater-controls .tr-repeater-collapse',
    '.tr-repeater-controls .tr-repeater-remove',
  ]);
  await expect(lists).toHaveScreenshot('list-buttons-modern.png');
  const chosen = lists.locator('.tr-search-multiple .tr-search-chosen-item').first();
  const removeChoice = chosen.locator('.tr-search-chosen-item-remove');
  await expect(chosen).toHaveCSS('background-color', 'rgb(246, 247, 247)');
  await removeChoice.hover();
  await expect(removeChoice).toHaveCSS('color', 'rgb(255, 255, 255)');
  await expect(removeChoice).toHaveCSS('text-shadow', 'none');
  await page.mouse.move(0, 0);
  await removeChoice.focus();
  await expect(removeChoice).toHaveCSS('color', 'rgb(255, 255, 255)');
  await expect(removeChoice).toHaveCSS('box-shadow', 'none');
  await page.route(/\/(wp-json|tr-api|\?rest_route).*search/i, (route) => route.fulfill({
    json: {
      search_type: 'post_type',
      items: [{ title: 'Fixture result', id: 1 }],
      count: 'Showing 1 result',
    },
  }));
  const search = lists.locator('.tr-search-single');
  await search.locator('.tr-search-input').pressSequentially('Fixture');
  await search.locator('.tr-search-result').first().click();
  await expectCompactControls(search, ['.tr-search-chosen-item-remove']);

  const components = page.locator('#fixture-button-components');
  await components.locator('.tr-builder-component-control').first().hover();
  await expectCompactControls(components, [
    '.tr-matrix-add-button',
    '.tr-matrix .tr-repeater-action-flip',
    '.tr-matrix .tr-repeater-action-collapse',
    '.tr-matrix .tr-repeater-action-clear',
    '.tr-matrix .tr-repeater-controls .tr-repeater-remove',
    '.tr-builder-add-button',
    '.tr-remove-builder-component',
  ]);
  await expect(components).toHaveScreenshot('component-buttons-modern.png');

  const pickers = page.locator('#fixture-button-pickers');
  await expectCompactControls(pickers, ['.wp-color-result']);
  const color = pickers.locator('.wp-picker-container').first();
  const colorText = color.locator('.wp-color-result-text');
  await expect(colorText).toHaveCSS('background-color', 'rgb(255, 255, 255)');
  const border = await color.locator('.wp-color-result').evaluate(button => getComputedStyle(button).borderColor);
  await expect(colorText).toHaveCSS('color', border);
  await color.locator('.wp-color-result').click();
  await expectCompactControls(color, ['.wp-picker-default']);
  const buttonSize = await colorText.evaluate(node => getComputedStyle(node).fontSize);
  await expect(color.locator('.wp-picker-default')).toHaveCSS('font-size', buttonSize);
  await expect(color).toHaveScreenshot('color-picker-buttons-modern.png');
  await color.locator('.wp-color-result').click();
  const customColor = pickers.locator('.wp-picker-container').last();
  await customColor.locator('.wp-color-result').click();
  await expectCompactControls(customColor, ['.wp-picker-clear']);
  await expect(customColor.locator('.wp-picker-clear')).toHaveCSS('font-size', buttonSize);
  await customColor.locator('.wp-color-result').click();
  const date = pickers.locator('.tr-date-picker');
  await expect(date).toHaveClass(/\bhasDatepicker\b/);
  await date.evaluate((input) => {
    // The fixed test clock prevents jQuery's fade from finishing.
    jQuery(input).datepicker('option', 'showAnim', '');
    input.scrollIntoView({ block: 'center' });
  });
  await date.click();
  const calendarSelector = '.tr-datepicker-container';
  const calendar = page.locator(calendarSelector);
  await expect(calendar).toBeInViewport({ ratio: 1 });
  await expect(calendar).toHaveCSS('opacity', '1');
  await expectCompactControls(calendar, ['.ui-datepicker-prev', '.ui-datepicker-next']);
  await calendar.locator('.ui-datepicker-next').click({ trial: true });
  await expect(page).toHaveScreenshot('calendar-navigation-buttons-modern.png', {
    clip: await clipAround(page, [calendarSelector]),
  });

  const editor = page.locator('#fixture-button-editor');
  await expectCompactControls(editor, ['.wp-media-buttons .insert-media', '.mce-toolbar .mce-btn button']);
  await expect(editor).toHaveScreenshot('wordpress-visual-editor-buttons-modern.png');
  await editor.locator('.switch-html').click();
  await expectCompactControls(editor, ['.quicktags-toolbar .ed_button']);
  await expect(editor).toHaveScreenshot('wordpress-editor-buttons-modern.png');

  const submit = page.getByRole('button', { name: 'Save example' });
  await expect(submit).toHaveAttribute('type', 'submit');
  await expect(submit).not.toHaveClass(/\bbutton-compact\b/);
  expect(await submit.evaluate((control) => {
    const original = document.createElement('input');
    original.type = 'submit';
    original.className = 'button button-primary';
    original.value = control.value;
    control.after(original);
    const nativeHeight = original.getBoundingClientRect().height;
    original.remove();
    return control.getBoundingClientRect().height - nativeHeight;
  })).toBe(0);

  await media.locator('.tr-image-picker-clear').press('Enter');
  await expect(media.locator('.tr-image-edit')).toHaveCount(0);
  await expect(media.locator('.tr-image-single')).toBeHidden();
  await media.locator('.tr-file-picker-button').press('Enter');
  await page.evaluate(() => {
    const picker = wp.media.frames.file_frame;
    const url = new URL('/wp-includes/images/media/default.svg', location.href).href;
    picker.state().get('selection').reset([new wp.media.model.Attachment({ id: 2, url })]);
    picker.trigger('select');
    picker.close();
  });
  const file = media.locator('.tr-file-picker-placeholder a');
  await expect(file).toBeVisible();
  const fileIcon = file.locator('.dashicons-format-image');
  await expect(fileIcon).toHaveAttribute('aria-hidden', 'true');
  const borderColor = await file.evaluate(link => getComputedStyle(link).borderTopColor);
  await expect(fileIcon).toHaveCSS('color', borderColor);
  await file.hover();
  await expect(fileIcon).toHaveCSS('color', borderColor);
  await expect(file).toHaveCSS('border-radius', '2px');
  await media.locator('.tr-file-picker-clear').press('Enter');
  await expect(file).toHaveCount(0);
  expect(errors).toEqual([]);
});

test('keeps icons on Items, Repeater and Matrix actions as their labels change', async ({ page }) => {
  const errors = watchForErrors(page);
  await page.goto(fixture);

  const lists = page.locator('#fixture-button-lists');
  const prepend = lists.locator('.tr-items-prepend');
  const append = lists.locator('.tr-items-append');
  await expectFieldButtonIcon(prepend, 'Add New', 'plus-alt2');
  await expectFieldButtonIcon(append, 'Add New', 'plus-alt2');
  await expectFieldButtonIcon(lists.locator('.tr-items-list-clear'), 'Clear All', 'no-alt');

  await append.press('Enter');
  await expectFieldButtonIcon(prepend, 'Limit Hit', 'plus-alt2');
  await expectFieldButtonIcon(append, 'Limit Hit', 'plus-alt2');
  const removeItem = lists.locator('.tr-items-list-item-remove').last();
  await expect(removeItem).toHaveAccessibleName('Remove Item');
  await removeItem.press('Enter');
  await expectFieldButtonIcon(append, 'Add New', 'plus-alt2');
  page.once('dialog', (dialog) => dialog.accept());
  await lists.locator('.tr-items-list-clear').press('Enter');
  await expect(append).toBeHidden();
  await expectFieldButtonIcon(prepend, 'Add New', 'plus-alt2');

  const repeater = lists.locator('.tr-repeater');
  const matrix = page.locator('#fixture-button-components .tr-matrix');
  const addPanel = matrix.locator('.tr-matrix-add-button');
  const addRow = repeater.locator('.tr-repeater-action-add');
  const appendRow = repeater.locator('.tr-repeater-action-add-append');
  await expectFieldButtonIcon(addRow, 'Add New', 'plus-alt2');
  await expectFieldButtonIcon(appendRow, 'Add New', 'plus-alt2');
  await expectFieldButtonIcon(addPanel, 'Add New', 'plus-alt2');

  for (const field of [repeater, matrix]) {
    const flip = field.locator('.tr-repeater-action-flip');
    await expectFieldButtonIcon(flip, 'Flip', 'leftright');
    await expect(flip.locator('.dashicons-leftright')).toHaveCSS('rotate', '90deg');
    await expectFieldButtonIcon(field.locator('.tr-repeater-action-clear'), 'Clear All', 'no-alt');
    const collapse = field.locator('.tr-repeater-action-collapse');
    await expectFieldButtonIcon(collapse, 'Contract', 'arrow-up-alt2');
    await collapse.press('Enter');
    await expectFieldButtonIcon(collapse, 'Expand', 'arrow-down-alt2');
    await collapse.press('Space');
    await expectFieldButtonIcon(collapse, 'Contract', 'arrow-up-alt2');
    const firstRow = field.locator('.tr-repeater-fields > .tr-repeater-group').first();
    await expect(firstRow.getByRole('button', { name: 'Remove' })).toHaveCSS('font-family', 'dashicons');
  }

  await appendRow.press('Enter');
  await expectFieldButtonIcon(addRow, 'Limit Hit', 'plus-alt2');
  await expectFieldButtonIcon(appendRow, 'Limit Hit', 'plus-alt2');
  const row = repeater.locator('ol.tr-repeater-fields > .tr-repeater-group').last();
  await row.getByRole('button', { name: 'Remove' }).press('Space');
  await expectFieldButtonIcon(appendRow, 'Add New', 'plus-alt2');

  await page.route('**/tr-api/matrix/**', (route) => route.fulfill({ status: 503, body: '' }), { times: 1 });
  await addPanel.press('Enter');
  await expectFieldButtonIcon(addPanel, 'Try again - Error 503', 'plus-alt2');
  await expect(addPanel).toBeEnabled();
  expect(errors).toEqual([]);
});

test('uses compact sizes for grid controls and their dialogs', async ({ page }) => {
  const errors = watchForErrors(page);
  await page.goto(fixture);

  const grid = page.locator('#fixture-button-grid .tr-data-grid');
  await expectCompactControls(grid, [
    '[data-tr-grid-wrap-toggle]',
    '[data-tr-grid-history-action="undo"]',
    '[data-tr-grid-history-action="redo"]',
    '[data-tr-grid-csv-import]',
    '[data-tr-grid-action="add-row"]',
    '[data-tr-grid-action="add-column"]',
    '[data-tr-grid-toggle]',
  ]);
  const seam = grid.locator('[data-tr-grid-insert="column"]:visible').first();
  await seam.hover();
  await expect(seam.locator('.tr-data-grid-insert-icon')).toHaveCSS('opacity', '1');
  await expectCompactControls(seam, ['.tr-data-grid-insert-icon']);
  await expect(grid.getByRole('button', { name: 'Undo grid change' })).toBeDisabled();
  await grid.getByRole('button', { name: 'Add row', exact: true }).click();
  await expectCompactControls(grid, ['[data-tr-grid-history-open]']);
  await expect(grid).toHaveScreenshot('compact-grid-buttons-modern.png');

  await grid.getByRole('button', { name: 'Column A actions' }).click();
  await expectCompactControls(grid, ['.tr-data-grid-menu-action']);
  await page.keyboard.press('Escape');

  await grid.getByRole('button', { name: 'History', exact: true }).click();
  const history = page.getByRole('dialog', { name: 'Grid history' });
  await expectCompactControls(history, ['.ui-dialog-titlebar-close', '.tr-data-grid-history-restore']);
  await history.getByRole('button', { name: 'Restore initial state' }).click();
  await expectCompactControls(history, ['[data-tr-grid-history-cancel]', '[data-tr-grid-history-confirm]']);
  await history.getByRole('button', { name: 'Cancel' }).click();
  await page.keyboard.press('Escape');
  await expect(history).toBeHidden();

  await grid.getByRole('button', { name: 'Import CSV' }).click();
  const importer = page.getByRole('dialog', { name: 'Import CSV or TSV' });
  await expectCompactControls(importer, ['.ui-dialog-titlebar-close']);
  await expectCompactControls(importer.locator('.ui-dialog-buttonpane'), ['.button']);
  await expectCompactFileButton(importer.locator('input[type="file"]'));
  await expect(importer.getByRole('button', { name: 'Replace grid' })).toBeDisabled();
  expect(errors).toEqual([]);
});

test('image color modes initialize together and replace or clear independently', async ({ page }) => {
  const errors = watchForErrors(page);
  await page.goto(fixture);
  const field = page.locator('#fixture-button-image-modes .tr-image-modes');
  const light = field.getByRole('radio', { name: 'Light mode' });
  const dark = field.getByRole('radio', { name: 'Dark mode' });
  const lightId = field.locator('[data-mode=light] input');
  const darkId = field.locator('[data-mode=dark] input');
  const insert = field.locator('.tr-image-picker-button');
  const clear = field.locator('.tr-image-picker-clear');
  const current = field.locator('.tr-image-variant:not([hidden])');
  const sync = field.getByRole('button', { name: 'Sync all' });
  await expect(light).toHaveCSS('border-radius', '2px 0px 0px 2px');
  await expect(dark).toHaveCSS('border-radius', '0px 2px 2px 0px');
  const updated = field.locator('.tr-button-option button.tr-image-updated');
  const choose = async (button, id, text) => {
    await button.click();
    await expect(page.locator('.media-modal:visible .media-button-select')).toHaveText(text);
    await page.evaluate(id => {
      const picker = wp.media.frames.image_frame;
      const url = new URL('/wp-includes/images/w-logo-blue.png', location.href).href;
      picker.state().get('selection').reset([new wp.media.model.Attachment({ id, url })]);
      picker.trigger('select');
      picker.close();
    }, id);
  };
  await expect(light).toBeChecked();
  await clear.click();
  await light.press('ArrowRight');
  await expect(dark).toBeChecked();
  await clear.click();
  await expect(sync).toBeDisabled();
  await choose(insert, 101, 'Insert for both modes');
  await expect(updated).toHaveCount(2);
  await expect(sync).toBeEnabled();
  await expect(lightId).toHaveValue('101');
  await expect(darkId).toHaveValue('101');
  await current.locator('img').hover();
  const replace = current.getByRole('button', { name: 'Replace image for dark mode' });
  await expect(replace).toHaveAttribute('title', 'Replace image for dark mode');
  await choose(replace, 102, 'Insert new dark image');
  await expect(updated).toHaveCount(1);
  await expect(dark).toHaveClass(/tr-image-updated/);
  await expect(current.locator('.tr-image-single')).toHaveClass(/tr-image-updated/);
  await expect(lightId).toHaveValue('101');
  await expect(darkId).toHaveValue('102');
  await expect(current.locator('.tr-image-edit')).toHaveAttribute('href', /post=102&/);
  await dark.press('ArrowLeft');
  await expect(light).toBeChecked();
  await choose(insert, 103, 'Insert new light image');
  await expect(updated).toHaveCount(1);
  await expect(light).toHaveClass(/tr-image-updated/);
  await expect(lightId).toHaveValue('103');
  await expect(darkId).toHaveValue('102');
  await current.locator('img').hover();
  await sync.click();
  await expect(updated).toHaveCount(2);
  await expect(darkId).toHaveValue('103');
  await dark.click();
  await expect(current.locator('.tr-image-edit')).toHaveAttribute('href', /post=103&/);
  await expect(current.locator('.tr-image-replace')).toHaveAttribute('title', 'Replace image for dark mode');
  await choose(insert, 104, 'Insert new dark image');
  await sync.click();
  await expect(lightId).toHaveValue('104');
  await expect(updated).toHaveCount(0);
  await light.click();
  await current.locator('img').hover();
  await current.getByRole('button', { name: 'Remove image for light mode' }).click();
  await expect(lightId).toHaveValue('');
  await expect(sync).toBeDisabled();
  await expect(darkId).toHaveValue('104');
  await dark.click();
  await clear.click();
  await expect(darkId).toHaveValue('0');
  expect(errors).toEqual([]);
});
