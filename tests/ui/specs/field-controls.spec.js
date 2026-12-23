const path = require('path');
const { test, expect } = require('@playwright/test');
const env = require('../env');
const { watchForErrors } = require('../helpers');

test.use({ storageState: path.join(env.authDir, env.schemes[0] + '.json') });

test('repeater tooltips keep independent targets and one hint handler per live button', async ({ page }) => {
    const errors = watchForErrors(page);
    await page.addInitScript(() => {
        const add = EventTarget.prototype.addEventListener;
        window.hintBindings = new WeakMap();
        EventTarget.prototype.addEventListener = function(type, ...args) {
            if (type === 'mouseenter' && this.matches?.('.wp-tooltip__toggle')) {
                window.hintBindings.set(this, (window.hintBindings.get(this) || 0) + 1);
            }
            return add.call(this, type, ...args);
        };
    });
    await page.goto('/wp-admin/admin.php?page=trcoreui_controls&tr_dev_tools=off');
    const form = page.locator('#tr-controls');
    await expect(form).toBeVisible();
    if (await form.getByText('Use a short heading.', { exact: true }).first().isVisible()) {
        await expect(form.locator('.tr-form-field-help:visible').first()).toHaveText('Use a short heading.');
        return;
    }
    const list = form.locator('.tr-repeater-fields:visible').first();
    const rows = list.locator(':scope > .tr-repeater-group');
    await rows.first().locator(':scope > .tr-repeater-insert').click();
    const row = rows.nth(1);
    await row.locator('.tr-repeater-action-add').click();
    await row.locator(':scope > .tr-repeater-controls .tr-repeater-clone').click();
    await expect(rows).toHaveCount(4);

    await rows.first().evaluate(row => row.style.setProperty('--tr-border-color', '#537abc'));
    await expect(rows.first()).toHaveCSS('border-top-color', 'rgb(83, 122, 188)');
    await expect(rows.first().locator('.wp-tooltip__toggle').first()).toHaveCSS('color', 'rgb(83, 122, 188)');
    await expect(row).toHaveCSS('border-top-color', 'rgb(204, 208, 212)');

    const ids = await form.locator('.tr-field-tooltip [id]').evaluateAll(nodes => nodes.map(node => node.id));
    expect(new Set(ids).size).toBe(ids.length);
    for (const button of [rows.first().getByRole('button', { name: 'Help for Heading' }),
        row.getByRole('button', { name: 'Available formats' }),
        rows.nth(2).getByRole('button', { name: 'Available formats' })]) {
        const tip = button.locator('..');
        const dialog = tip.locator('[role=dialog]');
        await button.scrollIntoViewIfNeeded();
        const state = await button.evaluate(button => {
            const label = button.closest('.tr-control-label');
            const center = el => el.getBoundingClientRect().top + el.getBoundingClientRect().height / 2;
            const id = button.getAttribute('popovertarget');
            for (const callback of TypeRocket.repeaterCallbacks) callback(jQuery(label));
            return {
                handlers: window.hintBindings.get(button),
                stable: button.getAttribute('popovertarget') === id,
                offset: Math.abs(center(label.querySelector('.tr-label')) - center(button)),
            };
        });
        expect(state.handlers).toBe(1);
        expect(state.stable).toBe(true);
        expect(state.offset).toBeLessThanOrEqual(0.5);
        await button.focus();
        await expect(tip.locator('.wp-tooltip__hint')).toBeVisible();
        await button.press('Enter');
        await expect(dialog).toBeVisible();
        await expect(form.locator('.tr-field-tooltip [role=dialog]:visible')).toHaveCount(1);
        await dialog.getByRole('button', { name: 'Close' }).click();
        await expect(dialog).toBeHidden();
    }
    await rows.nth(2).locator('input[name$="[format]"]').fill('Web');
    await form.getByText('Reload values').click();
    const saved = rows.nth(2).getByRole('button', { name: 'Available formats' });
    await saved.click();
    await expect(rows.nth(2).getByRole('dialog')).toContainText('For example, PDF.');
    await page.keyboard.press('Escape');
    await expect(rows.nth(2).getByRole('dialog')).toBeHidden();
    expect(errors).toEqual([]);
});

test('field controls survive a grouped repeater insert, clone, and form round trip', async ({ page }) => {
    const errors = watchForErrors(page);
    await page.goto('/wp-admin/admin.php?page=trcoreui_controls&tr_dev_tools=off');
    const form = page.locator('#tr-controls');
    await expect(form).toBeVisible();
    await expect(form).not.toContainText(/Deprecated:|Warning:|Fatal error:/);
    await expect(form.locator('.tr-date-clear .dashicons').first()).toHaveCSS('line-height', '20px');
    await form.getByRole('button', { name: 'Clear date' }).click();
    await expect(form.locator('[name="tr[launch]"]')).toHaveValue('');
    const secret = form.locator('[name="tr[secret]"]');
    await form.locator('.tr-password-toggle').click();
    await expect(secret).toHaveAttribute('type', 'text');
    await form.locator('.tr-password-toggle').click();
    await expect(secret).toHaveAttribute('type', 'password');
    const notes = form.locator('textarea');
    const height = (await notes.boundingBox()).height;
    await notes.fill('notes\n'.repeat(18));
    expect((await notes.boundingBox()).height).toBeGreaterThan(height);
    await notes.fill('');
    const overlay = form.locator('[name="tr[overlay]"]');
    const opacity = form.getByRole('slider', { name: 'Opacity' }).first();
    await expect(opacity).toHaveValue('50');
    const centers = await opacity.evaluate(slider => {
        const picker = slider.closest('.wp-picker-container');
        return [...picker.querySelectorAll('.wp-color-result, .tr-color-opacity, .tr-color-opacity input, .tr-color-opacity span')]
            .map(node => node.getBoundingClientRect().top + node.getBoundingClientRect().height / 2);
    });
    expect(Math.max(...centers) - Math.min(...centers)).toBeLessThanOrEqual(0.5);
    await opacity.press('Home');
    await expect(overlay).toHaveValue('#3858e900');
    await opacity.press('End');
    await expect(overlay).toHaveValue('#3858e9');
    await form.locator('.wp-color-result').first().click();
    await form.locator('.wp-picker-default').first().click();
    await expect(overlay).toHaveValue('#3858e980');
    await form.locator('.iris-palette').nth(1).click();
    await expect(overlay).toHaveValue('#03937980');
    await form.locator('.wp-color-result').first().click();
    const list = form.locator('.tr-repeater-fields:visible').first();
    const rows = list.locator(':scope > .tr-repeater-group');
    await expect(rows).toHaveCount(2);
    await expect(form.locator('.tr-repeater-group-template [name]')).toHaveCount(0);
    await expect(list).toHaveClass(/tr-repeater-numbered/);
    const headings = rows.locator(':scope > .tr-repeater-inputs > h2');
    await expect(headings).toHaveCount(2);
    await expect(headings.first()).toHaveCSS('display', 'flex');
    await expect(headings.first()).toHaveCSS('align-items', 'center');
    expect(await headings.first().evaluate(el => getComputedStyle(el, '::before').content)).toBe('counter(tr-repeater-row)');
    const insert = rows.first().locator(':scope > .tr-repeater-insert');
    await insert.hover();
    await expect(insert).toHaveCSS('opacity', '1');
    await insert.click();
    await expect(rows).toHaveCount(3);
    const row = rows.nth(1);
    await row.locator('input[name$="[heading]"]').fill('Inserted');
    await row.locator('.tr-radio-other label').click();
    await row.locator('.tr-radio-other-value').fill('Design systems');
    const label = await row.locator('.tr-radio-other label span').boundingBox();
    const other = await row.locator('.tr-radio-other-value').boundingBox();
    expect(other.y - label.y - label.height).toBeGreaterThanOrEqual(6);
    expect(Math.abs(other.x - label.x)).toBeLessThanOrEqual(2);
    await row.locator('.tr-repeater-action-add').click();
    await row.locator('input[name$="[format]"]').fill('PDF');
    const tint = row.locator('input[name$="[tint]"]');
    await row.locator('.wp-color-result:visible').click();
    await row.locator('.wp-color-picker:visible').fill('#123456');
    await row.locator('.wp-color-picker:visible').press('Tab');
    await expect(tint).toHaveValue('#123456');
    await row.locator('.tr-color-opacity input:visible').press('ArrowLeft');
    await expect(tint).toHaveValue('#123456fc');
    await row.locator(':scope > .tr-repeater-controls .tr-repeater-clone').click();
    await expect(rows).toHaveCount(4);
    await expect(insert).toBeHidden();
    await expect(headings).toHaveCount(4);
    await expect(row.locator('.tr-repeater-fields:visible')).not.toHaveClass(/tr-repeater-numbered/);
    await expect(rows.nth(2).locator('input[name$="[heading]"]')).toHaveValue('Inserted');
    await rows.nth(2).locator('input[name$="[heading]"]').fill('Copy');
    await rows.nth(2).locator('input[name$="[format]"]').fill('Web');
    await expect(row.locator('input[name$="[format]"]')).toHaveValue('PDF');
    const copy = rows.nth(2);
    await expect(copy.locator('input[name$="[tint]"]')).toHaveValue('#123456fc');
    await copy.locator('.tr-color-opacity input:visible').press('Home');
    await expect(tint).toHaveValue('#123456fc');
    await form.getByText('Reload values').click();
    await expect(overlay).toHaveValue('#03937980');
    await expect(tint).toHaveValue('#123456fc');
    await expect(copy.locator('input[name$="[tint]"]')).toHaveValue('#12345600');
    await copy.locator('.wp-color-result:visible').click();
    await copy.locator('.wp-picker-clear:visible').click();
    await expect(copy.locator('input[name$="[tint]"]')).toHaveValue('');
    await expect(rows).toHaveCount(4);
    await expect(form.locator('.tr-repeater-group-template [name]')).toHaveCount(0);
    await expect(rows.last().locator('input[name$="[heading]"]')).toHaveValue('Engineering');
    await expect(row.locator('.tr-radio-other-value')).toHaveValue('Design systems');
    await expect(row.locator('.tr-radio-other input[type=radio]')).toBeChecked();
    await row.getByText('Product', { exact: true }).click();
    await expect(row.locator('.tr-radio-other-value')).toBeDisabled();
    await expect(row.locator('input[name$="[format]"]')).toHaveValue('PDF');
    await expect(rows.nth(2).locator('input[name$="[format]"]')).toHaveValue('Web');
    await expect(form.locator('[name="tr[launch]"]')).toHaveValue('');
    await rows.nth(2).locator(':scope > .tr-repeater-controls .tr-repeater-remove').click();
    await expect(rows).toHaveCount(3);
    await insert.press('Enter');
    await expect(rows).toHaveCount(4);
    expect(errors).toEqual([]);
});
