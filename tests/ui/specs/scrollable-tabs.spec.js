const path = require('path');
const { test, expect } = require('@playwright/test');
const env = require('../env');
const { serveCssOverrides, watchForErrors } = require('../helpers');

test.use({ storageState: path.join(env.authDir, env.schemes[0] + '.json') });

test('tab scrolling follows the Repeater and Matrix field lifecycle', async ({ page }) => {
  const errors = watchForErrors(page);
  await serveCssOverrides(page);
  await page.goto('/wp-admin/admin.php?page=trcoreui_scrolltabs&tr_dev_tools=off');

  const fixture = page.locator('#fixture-scroll-tabs');
  const repeater = fixture.locator('.tr-repeater').first();
  const rows = repeater.locator(':scope > .tr-repeater-fields > .tr-repeater-group');
  const saved = rows.last();
  const templates = fixture.locator('.tr-repeater-group-template');
  const stripOf = row => row.locator('.tr-tabbed-sections').first();
  const contentOf = row => row.locator('input[name$="[tab_content]"]').first();

  async function scrollOnce(strip) {
    const list = strip.locator(':scope > .tr-tabs');
    const forward = strip.getByRole('button', { name: 'Scroll tabs forward' });
    await expect(forward).toBeVisible();
    await expect(strip.locator(':scope > .tr-tab-scroll')).toHaveCount(2);
    const destination = await list.evaluate(el => Math.min(
      el.scrollWidth - el.clientWidth,
      el.scrollLeft + Math.round(el.clientWidth * 0.8)
    ));
    await forward.click();
    await expect.poll(() => list.evaluate(el => el.scrollLeft)).toBeCloseTo(destination, 0);
  }

  await expect(templates.first()).toBeAttached();
  await expect(templates.locator('.tr-tab-scroll')).toHaveCount(0);
  await expect(contentOf(saved)).toHaveValue('Saved content');
  await scrollOnce(stripOf(saved));
  const savedPosition = await stripOf(saved).locator('.tr-tabs').evaluate(el => el.scrollLeft);

  await repeater.locator(':scope > .controls .tr-repeater-action-add').click();
  await expect(rows).toHaveCount(2);
  const added = rows.first();
  await scrollOnce(stripOf(added));
  await expect(contentOf(added)).toHaveValue('');

  await saved.locator(':scope > .tr-repeater-controls .tr-repeater-clone').click();
  await expect(rows).toHaveCount(3);
  const duplicate = rows.last();
  await scrollOnce(stripOf(duplicate));
  await expect(contentOf(duplicate)).toHaveValue('Saved content');
  expect(await contentOf(duplicate).getAttribute('name')).not.toBe(await contentOf(rows.nth(1)).getAttribute('name'));
  const advanced = stripOf(duplicate).getByRole('link', { name: 'Advanced Settings' });
  await advanced.focus();
  await advanced.press('Enter');
  await expect(duplicate.locator('input[name$="[tab_settings]"]').first()).toBeVisible();
  await expect(contentOf(rows.nth(1))).toBeVisible();
  await expect.poll(() => stripOf(rows.nth(1)).locator('.tr-tabs').evaluate(el => el.scrollLeft)).toBe(savedPosition);
  await duplicate.locator(':scope > .tr-repeater-controls .tr-repeater-remove').click();
  await expect(rows).toHaveCount(2);

  const nested = added.locator('.tr-repeater').first();
  await nested.locator(':scope > .controls .tr-repeater-action-add').click();
  await scrollOnce(stripOf(nested.locator(':scope > .tr-repeater-fields > .tr-repeater-group')));
  await expect(templates.locator('.tr-tab-scroll')).toHaveCount(0);

  const matrix = fixture.locator('.tr-matrix');
  await matrix.locator('.tr-matrix-add-button').click();
  await scrollOnce(stripOf(matrix.locator('.tr-matrix-fields > .tr-repeater-group')));
  expect(errors).toEqual([]);
});
