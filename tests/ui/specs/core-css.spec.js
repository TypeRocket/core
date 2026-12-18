// Covers the parts of core.css that take their accent colour from the admin
// colour scheme: form fields, the searchable select (Chosen), items, search,
// repeater and tabs. Every test runs once per scheme.
const path = require('path');
const { test, expect } = require('@playwright/test');
const env = require('../env');
const { serveCssOverrides, watchForErrors, computed, clipAround } = require('../helpers');

// Dev Tools, when it is on, draws a bar over the page. Keep it out of the pictures.
const FIXTURE = '/wp-admin/admin.php?page=trcoreui_fixture&tr_dev_tools=off';

const section = (name) => `#tr-core-ui-fixture .tr-control-section:has([name="tr[${name}]"], [name="tr[${name}][]"])`;

for (const scheme of env.schemes) {
  test.describe(`${scheme} scheme`, () => {
    test.use({ storageState: path.join(env.authDir, `${scheme}.json`) });

    let errors;

    test.beforeEach(async ({ page }) => {
      errors = watchForErrors(page);
      await serveCssOverrides(page);
      await page.goto(FIXTURE);
      await expect(page.locator('body')).toHaveClass(new RegExp(`admin-color-${scheme}`));
      await expect(page.locator('#tr-core-ui-fixture .chosen-container').first()).toBeVisible();
    });

    test.afterEach(() => {
      expect(errors, 'JavaScript errors on the page').toEqual([]);
    });

    test('fields at rest', async ({ page }) => {
      await expect(page.locator('#fixture-fields')).toHaveScreenshot(`fields-${scheme}.png`);
    });

    test('toggle with focus', async ({ page }) => {
      await page.locator(`${section('fixture_toggle')} label.tr-toggle-box-label`).focus();
      await expect(page.locator(section('fixture_toggle'))).toHaveScreenshot(`toggle-focus-${scheme}.png`);
    });

    test('select with focus', async ({ page }) => {
      await page.locator('select[name="tr[fixture_select]"]').focus();
      await expect(page.locator(section('fixture_select'))).toHaveScreenshot(`select-focus-${scheme}.png`);
    });

    test('searchable select open', async ({ page }) => {
      const field = section('fixture_chosen');

      await page.locator(`${field} .chosen-container`).click();
      await expect(page.locator(`${field} .chosen-drop .chosen-results li`).first()).toBeVisible();
      await page.locator(`${field} .chosen-results li`, { hasText: 'Option C' }).hover();

      await expect(page).toHaveScreenshot(`chosen-open-${scheme}.png`, {
        clip: await clipAround(page, [field, `${field} .chosen-drop`]),
      });
    });

    test('searchable select filtered by typing', async ({ page }) => {
      const field = section('fixture_chosen');

      await page.locator(`${field} .chosen-container`).click();
      await page.locator(`${field} .chosen-search input`).pressSequentially('Option A', { delay: 20 });
      await expect(page.locator(`${field} .chosen-results li:visible`)).toHaveCount(1);
      await expect(page.locator(`${field} .chosen-results li:visible`)).toContainText('Option A');

      await expect(page).toHaveScreenshot(`chosen-filtered-${scheme}.png`, {
        clip: await clipAround(page, [field, `${field} .chosen-drop`]),
      });
    });

    test('searchable select picks an option', async ({ page }) => {
      const field = section('fixture_chosen');

      await page.locator(`${field} .chosen-container`).click();
      await page.locator(`${field} .chosen-results li`, { hasText: 'Option C' }).click();

      await expect(page.locator('select[name="tr[fixture_chosen]"]')).toHaveValue('c');
      await expect(page.locator(`${field} .chosen-single span`)).toHaveText('Option C');
    });

    test('searchable multiple select open', async ({ page }) => {
      const field = section('fixture_chosen_multiple');

      await page.locator(`${field} .chosen-choices`).click();
      await expect(page.locator(`${field} .chosen-drop .chosen-results li`).first()).toBeVisible();
      await page.locator(`${field} .chosen-results li`, { hasText: 'Option B' }).hover();

      await expect(page).toHaveScreenshot(`chosen-multiple-open-${scheme}.png`, {
        clip: await clipAround(page, [field, `${field} .chosen-drop`]),
      });
    });

    test('searchable multiple select adds and removes options', async ({ page }) => {
      const field = section('fixture_chosen_multiple');
      const chosen = () => page.locator(`${field} .search-choice span`).allTextContents();

      expect(await chosen()).toEqual(['Option A', 'Option C']);

      await page.locator(`${field} .chosen-choices`).click();
      await page.locator(`${field} .chosen-results li`, { hasText: 'Option B' }).click();
      expect((await chosen()).sort()).toEqual(['Option A', 'Option B', 'Option C']);

      await page.locator(`${field} .search-choice`, { hasText: 'Option A' }).locator('.search-choice-close').click();
      expect((await chosen()).sort()).toEqual(['Option B', 'Option C']);
    });

    test('items list item with focus', async ({ page }) => {
      await page.locator('#tr-core-ui-fixture .tr-items-list-item').first().focus();
      await expect(page.locator('#tr-core-ui-fixture .tr-items-list')).toHaveScreenshot(`items-focus-${scheme}.png`);
    });

    test('search results', async ({ page }) => {
      const field = section('fixture_search');

      // Fixed results, so the picture does not depend on the posts in the test site.
      await page.route(/\/(wp-json|tr-api|\?rest_route).*search/i, (route) =>
        route.fulfill({
          status: 200,
          contentType: 'application/json',
          body: JSON.stringify({
            search_type: 'post_type',
            items: [
              { title: '<b>Fixture</b> result one', id: 1 },
              { title: '<b>Fixture</b> result two', id: 2 },
            ],
            count: 'Showing 2 results',
          }),
        })
      );

      await page.locator(`${field} .tr-search-input`).pressSequentially('Fixture', { delay: 20 });

      const results = page.locator(`${field} .tr-search-result`);
      await expect(results.first()).toBeVisible();
      await results.nth(1).hover();

      await expect(page.locator(field)).toHaveScreenshot(`search-results-${scheme}.png`);
    });

    test('repeater group with focus', async ({ page }) => {
      const repeater = page.locator('#tr-core-ui-fixture .tr-repeater').first();

      await repeater.locator('.tr-repeater-fields > .tr-repeater-group').first().focus();
      await expect(repeater).toHaveScreenshot(`repeater-focus-${scheme}.png`);
    });

    test('tabs on the left', async ({ page }) => {
      const tabs = page.locator('#fixture-tabs-left');

      await expect(tabs).toHaveScreenshot(`tabs-left-${scheme}.png`);

      await tabs.locator('.tr-tab-layout-tabs li', { hasText: 'Tab Two' }).hover();
      await expect(tabs).toHaveScreenshot(`tabs-left-hover-${scheme}.png`);

      await tabs.locator('.tr-tab-layout-tabs li', { hasText: 'Tab Two' }).locator('a').first().click();
      await expect(tabs.locator('[name="tr[tab_two_text]"]')).toBeVisible();
      await page.mouse.move(0, 0);
      await expect(tabs).toHaveScreenshot(`tabs-left-second-${scheme}.png`);
    });

    test('tabs on the top', async ({ page }) => {
      const tabs = page.locator('#fixture-tabs-top');

      await expect(tabs).toHaveScreenshot(`tabs-top-${scheme}.png`);

      await tabs.locator('.tr-tabs li', { hasText: 'Top Two' }).locator('a').first().hover();
      await expect(tabs).toHaveScreenshot(`tabs-top-hover-${scheme}.png`);
    });

    test('colours', async ({ page }) => {
      const colours = {
        maxlength: await computed(page, '#tr-core-ui-fixture .tr-maxlength span', ['color']),
        toggleOn: await computed(page, '#tr-core-ui-fixture .tr-toggle-box input:checked + label', ['background-color']),
        chosenChoice: await computed(page, '#tr-core-ui-fixture .chosen-container-multi .search-choice', ['color', 'border-top-color']),
        tabLeftLink: await computed(page, '#fixture-tabs-left .tr-tab-layout-tabs a', ['color']),
        tabLeftActive: await computed(page, '#fixture-tabs-left .tr-tab-layout-tabs .active', ['border-left-color']),
        tabTopIcon: await computed(page, '#fixture-tabs-top .tr-tabs .tab-icon', ['color']),
        profileColor: await page.evaluate(() => getComputedStyle(document.body).getPropertyValue('--tr-profile-color').trim()),
        profileColorDark: await page.evaluate(() => getComputedStyle(document.body).getPropertyValue('--tr-profile-color-dark').trim()),
        wpThemeColor: await page.evaluate(() => getComputedStyle(document.body).getPropertyValue('--wp-admin-theme-color').trim()),
      };

      expect(JSON.stringify(colours, null, 2)).toMatchSnapshot(`colours-${scheme}.txt`);
    });
  });
}
