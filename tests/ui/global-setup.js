const fs = require('fs');
const path = require('path');
const crypto = require('crypto');
const { chromium } = require('@playwright/test');
const env = require('./env');
const { wp, userLogin, removeUser } = require('./wp');

// Make one admin user per colour scheme and save a signed-in session for each.
module.exports = async () => {
  fs.mkdirSync(env.authDir, { recursive: true });

  const browser = await chromium.launch();

  for (const scheme of env.schemes) {
    const login = userLogin(scheme);
    const password = crypto.randomBytes(18).toString('hex');

    removeUser(login);

    wp(`user create ${login} ${login}@example.test --role=administrator --user_pass=${password}`);
    wp(`user meta update ${login} admin_color ${scheme}`);
    // Keep first-run pointers and notices out of the pictures.
    wp(`user meta update ${login} show_welcome_panel 0`);

    const context = await browser.newContext({ baseURL: env.baseURL, ignoreHTTPSErrors: true });
    const page = await context.newPage();

    // Land on the profile screen. The dashboard would make an "Auto Draft" post.
    await page.goto('/wp-login.php?redirect_to=' + encodeURIComponent(env.baseURL + '/wp-admin/profile.php'));
    await page.fill('#user_login', login);
    await page.fill('#user_pass', password);
    await Promise.all([page.waitForURL(/wp-admin\/profile\.php/), page.click('#wp-submit')]);

    await context.storageState({ path: path.join(env.authDir, `${scheme}.json`) });
    await context.close();
  }

  await browser.close();
};
