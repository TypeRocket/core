const path = require('path');
const { test, expect } = require('@playwright/test');
const env = require('../env');
const { watchForErrors } = require('../helpers');
const { wp, userLogin } = require('../wp');

test.use({ storageState: path.join(env.authDir, env.schemes[0] + '.json') });

// Target just the controls owned by this row, excluding its nested repeater and hidden templates.
const fields = row => row.locator(':scope > .tr-repeater-inputs > .tr-control-section:not(:has(.tr-repeater))');
const children = row => row.locator('.tr-repeater-fields > [data-id=entries]');
const clone = row => row.locator(':scope > .tr-repeater-controls .tr-repeater-clone').click();
const image = id => ({ id, type: 'image', url: '/wp-includes/images/w-logo-blue.png' });

async function selectMedia(button, kind, ...items) {
    await button.click();
    await button.page().evaluate(({ kind, items }) => {
        const frame = wp.media.frames[kind + '_frame'];
        frame.state().get('selection').reset(items.map(item => new wp.media.model.Attachment({
            ...item, url: new URL(item.url, location.href).href,
        })));
        frame.trigger('select');
        frame.close();
    }, { kind, items });
}

async function checkForm(form) {
    await expect(form.locator('.tr-field-tooltip')).toHaveCount(0);
    await expect(form.locator('.tr-repeater-group-template [name]')).toHaveCount(0);
    await expect(form.locator('[name*="{{"]')).toHaveCount(0);
    await expect(form).not.toContainText(/Deprecated:|Warning:|Fatal error:/);
}

test('Core fields keep row-specific controls and values through nested clones and reload', async ({ page }) => {
    test.setTimeout(60000);
    const errors = watchForErrors(page);
    const file = wp('post create --post_type=attachment --post_status=inherit --post_mime_type=application/zip'
        + ' --guid=' + env.baseURL + '/fixture.zip --user=' + userLogin(env.schemes[0]) + ' --porcelain');
    const category = wp('option get default_category');
    await page.route(/\/(wp-json|tr-api|\?rest_route).*search/i, route => route.fulfill({
        json: { search_type: 'taxonomy', items: [{ title: 'Fixture result', id: Number(category) }], count: '1' },
    }));
    await page.goto('/wp-admin/admin.php?page=trcoreui_rows&tr_dev_tools=off');
    const form = page.locator('#tr-rows');
    const rows = form.locator('.tr-repeater-fields > [data-id=sections]');
    await expect(rows).toHaveCount(1);
    const saved = rows.first();
    await expect(children(saved)).toHaveCount(1);
    await checkForm(form);
    await form.locator('.tr-repeater-action-add-append:visible').last().click();
    await expect(rows).toHaveCount(2);
    const row = rows.nth(1);
    await row.locator('.tr-repeater-action-add').click();
    const nested = children(row);
    await expect(nested).toHaveCount(1);

    for (const [index, scope] of [fields(row), fields(nested.first())].entries()) {
        const price = scope.locator('input[name$="[price]"]');
        await price.fill(String(index + 5));
        await expect(scope.locator('.before')).toHaveText('$');
        await expect(scope.locator('.after')).toHaveText('/mo');
        await scope.locator('.tr-password-toggle').click();
        await expect(scope.locator('input[name$="[secret]"]')).toHaveAttribute('type', 'text');
        const notes = scope.locator('textarea');
        const height = (await notes.boundingBox()).height;
        await notes.fill(('Line ' + index + '\n').repeat(20));
        expect((await notes.boundingBox()).height).toBeGreaterThan(height);
        await scope.locator('.tr-radio-other label').click();
        await scope.locator('.tr-radio-other-value').fill('Custom ' + index);
        const date = scope.locator('.tr-date-picker');
        await expect(date).toHaveClass(/hasDatepicker/);
        await date.fill('24/05/2026');
        await date.press('Escape');
        await scope.locator('.wp-color-result').click();
        await scope.locator('.tr-color-opacity input').press('ArrowLeft');
        await scope.locator('.wp-color-result').click();
        await expect(scope.locator('[name$="[tint]"]')).toHaveValue('#3858e97d');
        const modes = scope.locator('.tr-image-modes');
        await selectMedia(modes.locator('.tr-image-picker-button'), 'image', image(2147483001));
        await modes.getByRole('radio', { name: 'Dark mode' }).click();
        await modes.locator('[data-mode=dark] img').hover();
        await selectMedia(modes.getByRole('button', { name: 'Replace image for dark mode' }), 'image', image(2147483002));
        await expect(modes.locator('[data-mode=light] input')).toHaveValue('2147483001');
        await selectMedia(scope.locator('.tr-image-picker-button').last(), 'image', image(2147483001));
        await selectMedia(scope.locator('.tr-file-picker-button'), 'file', { id: Number(file), url: '/fixture.zip' });
        await expect(scope.locator('.dashicons-media-archive')).toHaveCount(1);
        for (const search of ['.tr-search-single', '.tr-search-multiple']) {
            await scope.locator(search + ' .tr-search-input').pressSequentially('Test');
            await scope.locator(search + ' .tr-search-result').first().click();
            await expect(scope.locator(search + ' .tr-search-chosen-item-remove')).toHaveCount(1);
        }
    }

    await clone(nested.first());
    await expect(nested).toHaveCount(2);
    await clone(row);
    await expect(rows).toHaveCount(3);
    const copy = rows.nth(2);
    const edited = [fields(copy), fields(children(copy).first()), fields(nested.last())];
    for (const scope of edited) {
        await expect(scope.locator('input[name$="[secret]"]')).toHaveAttribute('type', 'password');
        await scope.locator('.tr-password-toggle').click();
        await expect(scope.locator('input[name$="[secret]"]')).toHaveAttribute('type', 'text');
        await scope.locator('.tr-date-clear').click();
        await scope.locator('.tr-radio-other-value').fill('Edited');
        await scope.locator('.wp-color-result').click();
        await scope.locator('.tr-color-opacity input').press('End');
        await scope.locator('.wp-color-result').click();
        await scope.locator('.tr-image-sync').click();
        await scope.locator('.tr-image-picker-clear').last().click();
        await scope.locator('.tr-file-picker-clear').click();
        await scope.locator('.tr-search-single .tr-search-chosen-item-remove').click();
        await scope.locator('.tr-search-multiple .tr-search-chosen-item-remove').click();
    }
    await checkForm(form);
    await form.getByText('Reload values').click();
    await expect(rows).toHaveCount(3);
    await expect(children(copy)).toHaveCount(2);
    await checkForm(form);
    for (const [index, scope] of [fields(row), fields(nested.first())].entries()) {
        await expect(scope.locator('input[name$="[price]"]')).toHaveValue(String(index + 5));
        await expect(scope.locator('textarea')).toHaveValue(new RegExp('Line ' + index));
        await expect(scope.locator('.tr-radio-other-value')).toHaveValue('Custom ' + index);
        await expect(scope.locator('.tr-date-picker')).toHaveValue('24/05/2026');
        await expect(scope.locator('[name$="[tint]"]')).toHaveValue('#3858e97d');
        await expect(scope.locator('[name$="[logo]"]')).toHaveValue('2147483001');
        await expect(scope.locator('[name$="[logo_dark]"]')).toHaveValue('2147483002');
        await expect(scope.locator('[name$="[thumbnail]"]')).toHaveValue('2147483001');
        await expect(scope.locator('.dashicons-media-archive')).toHaveCount(1);
        await expect(scope.locator('[name$="[target]"]')).toHaveValue(category);
        await expect(scope.locator('[name$="[links][]"]')).toHaveValue(category);
    }
    for (const scope of edited) {
        await expect(scope.locator('.tr-radio-other-value')).toHaveValue('Edited');
        await expect(scope.locator('.tr-date-picker')).toHaveValue('');
        await expect(scope.locator('[name$="[tint]"]')).toHaveValue('#3858e9');
        await expect(scope.locator('[name$="[logo]"]')).toHaveValue('2147483002');
        await expect(scope.locator('[name$="[logo_dark]"]')).toHaveValue('2147483002');
        await expect(scope.locator('.tr-image-single img')).toHaveCount(2);
        await expect(scope.locator('.dashicons-media-archive, .tr-search-chosen-item-remove')).toHaveCount(0);
    }
    await expect(fields(saved).locator('input[name$="[price]"]')).toHaveAttribute('name', 'tr[sections][170000000001][price]');
    await expect(fields(children(saved).first()).locator('input[name$="[price]"]'))
        .toHaveAttribute('name', 'tr[sections][170000000001][entries][170000000009][price]');
    expect(errors).toEqual([]);
});

test('repeater hooks leave templates inert and preserve initialized widgets on a second pass', async ({ page }) => {
    const errors = watchForErrors(page);
    await page.goto('/wp-admin/admin.php?page=trcoreui_rows&tr_dev_tools=off');
    const form = page.locator('#tr-rows');
    const rows = form.locator('.tr-repeater-fields > [data-id=sections]');
    await expect(rows).toHaveCount(1);
    const hooked = await page.evaluateHandle(() => {
        const rows = [];
        TypeRocket.repeaterCallbacks.push(root => rows.push({
            id: root[0].dataset.id,
            activeTemplates: root.find('.tr-repeater-group-template [name]').length,
            unresolved: root.find('[name*="{{"]').length,
        }));
        return rows;
    });
    await clone(rows.first());
    const copied = rows.last();
    await copied.locator('.tr-repeater-action-add').click();
    await clone(children(copied).first());
    await expect(children(copied)).toHaveCount(3);
    expect(await hooked.jsonValue()).toEqual(['sections', 'entries', 'entries'].map(id => ({
        id, activeTemplates: 0, unresolved: 0,
    })));
    await expect(form.locator('.tr-repeater-group-template :is(.wp-picker-container, .hasDatepicker, .ui-sortable, .tr-image-actions)')).toHaveCount(0);
    const scope = fields(children(copied).last());
    await scope.locator('.tr-password-toggle').click();
    const stats = await copied.evaluate(row => {
        const date = row.querySelector('.tr-date-picker');
        const datepicker = jQuery.data(date, 'datepicker');
        const slider = row.querySelector('.tr-color-opacity input');
        for (const callback of TypeRocket.repeaterCallbacks) callback(jQuery(row));
        return {
            sameDate: !!datepicker && jQuery.data(date, 'datepicker') === datepicker,
            sameSlider: slider.isConnected,
            count: row.querySelectorAll('.tr-color-opacity input').length,
        };
    });
    expect(stats).toEqual({ sameDate: true, sameSlider: true, count: 4 });
    await expect(scope.locator('input[name$="[secret]"]')).toHaveAttribute('type', 'text');
    await expect(scope.locator('.tr-search-selected-multiple')).toHaveClass(/ui-sortable/);
    await expect(scope.locator('.tr-image-sync')).toBeDisabled();
    // One keypress should move exactly one place, even after the hook ran twice.
    const first = children(copied).first();
    await fields(first).locator('input[name$="[price]"]').fill('42');
    await first.focus();
    await page.keyboard.press('ArrowDown');
    await expect(fields(children(copied).nth(1)).locator('input[name$="[price]"]')).toHaveValue('42');
    await checkForm(form);
    expect(errors).toEqual([]);
});

test('duplicating saved zero-based rows changes only the owning key, even when the child key matches', async ({ page }) => {
    const errors = watchForErrors(page);
    await page.goto('/wp-admin/admin.php?page=trcoreui_rows&short_keys=1&tr_dev_tools=off');
    const form = page.locator('#tr-rows');
    const rows = form.locator('.tr-repeater-fields > [data-id=sections]');
    const original = rows.first();
    const entries = children(original);
    const price = row => fields(row).locator('input[name$="[price]"]');
    await expect(price(entries.first())).toHaveValue('7');
    await clone(entries.first());
    await expect(entries).toHaveCount(2);
    await expect(price(entries.last())).toHaveAttribute('name', /^tr\[sections\]\[0\]\[entries\]\[\d{9,}\]\[price\]$/);
    await price(entries.last()).fill('8');
    await clone(original);
    const copy = rows.last();
    await expect(rows).toHaveCount(2);
    await expect(price(children(copy).first())).toHaveAttribute('name', /^tr\[sections\]\[\d{9,}\]\[entries\]\[0\]\[price\]$/);
    await price(children(copy).first()).fill('9');
    await copy.locator('.tr-repeater-action-add').click();
    await price(children(copy).first()).fill('10');
    await checkForm(form);
    const ids = await form.locator('[id^=tr_field_]').evaluateAll(nodes => nodes.map(node => node.id));
    expect(new Set(ids).size).toBe(ids.length);
    const help = await price(children(copy).first()).evaluate(input => {
        const label = input.labels[0];
        return document.getElementById(label.getAttribute('aria-describedby'))?.textContent;
    });
    expect(help).toBe('Monthly price');
    await form.getByText('Reload values').click();
    await expect(rows).toHaveCount(2);
    await expect(entries).toHaveCount(2);
    await expect(children(copy)).toHaveCount(3);
    await expect(price(entries.first())).toHaveValue('7');
    await expect(price(entries.last())).toHaveValue('8');
    await expect(price(children(copy).nth(0))).toHaveValue('10');
    await expect(price(children(copy).nth(1))).toHaveValue('9');
    await expect(price(children(copy).nth(2))).toHaveValue('8');
    expect(errors).toEqual([]);
});

test('expanding one nested row leaves native label clicks and search clearing intact', async ({ page }) => {
    const errors = watchForErrors(page);
    await page.route(/\/(wp-json|tr-api|\?rest_route).*search/i, route => route.fulfill({
        json: { search_type: 'taxonomy', items: [{ title: 'Test result', id: 1 }], count: '1' },
    }));
    await page.goto('/wp-admin/admin.php?page=trcoreui_rows&tr_dev_tools=off');
    const parent = page.locator('#tr-rows .tr-repeater-fields > [data-id=sections]').first();
    const entry = children(parent).first();
    await parent.locator('.tr-repeater-action-collapse').click();
    await entry.locator(':scope > .tr-repeater-controls .tr-repeater-collapse').click();
    await expect(entry).toHaveClass(/tr-repeater-group-expanded/);
    await entry.locator('.tr-radio-other label').click();
    await expect(entry.locator('.tr-radio-other-value')).toBeEnabled();
    await entry.locator('.tr-radio-other-value').pressSequentially('Other value');
    await expect(entry.locator('.tr-radio-other-value')).toHaveValue('Other value');

    for (const selector of ['.tr-search-single', '.tr-search-multiple']) {
        const field = entry.locator(selector);
        const input = field.locator('.tr-search-input');
        await input.pressSequentially('Test');
        await expect(field.locator('.tr-search-result')).toHaveCount(1);
        await input.dispatchEvent('search', { bubbles: true });
        await expect(field.locator('.tr-search-result')).toHaveCount(0);
        await input.pressSequentially('s');
        await expect(field.locator('.tr-search-result')).toHaveCount(1);
        await input.fill('');
        await expect(field.locator('.tr-search-result')).toHaveCount(0);
    }
    await expect(parent).not.toHaveClass(/tr-repeater-group-collapsed|tr-repeater-group-expanded/);
    expect(errors).toEqual([]);
});
