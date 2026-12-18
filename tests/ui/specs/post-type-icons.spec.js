const path = require('path');
const { test, expect } = require('@playwright/test');
const env = require('../env');
const { watchForErrors } = require('../helpers');

test.use({ storageState: path.join(env.authDir, 'modern.json') });

test('post-type Repeater offers registered SVGs and bundled Dashicons', async ({ page }) => {
  const errors = watchForErrors(page);
  await page.goto('/wp-admin/admin.php?page=typerocket_ui_register&tr_dev_tools=off');

  const repeater = page.locator('.tr-repeater').filter({ has: page.locator('select[data-tr-name$="[icon]"]') }).first();
  await repeater.locator(':scope > .controls .tr-repeater-action-add').click();
  const select = repeater.locator('select[name$="[icon]"]').first();
  const chosen = select.locator('+ .chosen-container');
  await expect(select.locator('option[value="core/plus"]')).toHaveCount(0);

  await chosen.locator('.chosen-single').click();
  const search = chosen.locator('.chosen-search input');
  await search.pressSequentially('core-admin/pin');
  const svg = chosen.locator('.chosen-results li.active-result').filter({ hasText: /^core-admin\/pin\b/ }).first();
  await expect(svg).toBeVisible();
  await expect(svg).toContainText('★');
  await expect(svg).toHaveAttribute('title', /WordPress Admin/);
  await expect(chosen.locator('.chosen-drop')).toHaveScreenshot('post-type-registered-icons-modern.png');
  await search.press('Enter');
  await expect(select).toHaveValue('core-admin/pin');
  await expect(chosen.locator('.chosen-single')).toHaveAttribute('title', /WordPress Admin/);

  await chosen.locator('.chosen-single').click();
  await search.pressSequentially('dashicons-book');
  await chosen.locator('.chosen-results li.active-result').filter({ hasText: /^dashicons-book$/ }).click();
  await expect(select).toHaveValue('dashicons-book');
  await expect(chosen.locator('.chosen-single')).not.toHaveAttribute('title');
  expect(errors).toEqual([]);
});
