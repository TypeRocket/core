const { defineConfig } = require('@playwright/test');
const env = require('./env');

module.exports = defineConfig({
  testDir: './specs',
  globalSetup: require.resolve('./global-setup'),
  globalTeardown: require.resolve('./global-teardown'),
  // One worker: the tests share one WordPress site.
  workers: 1,
  fullyParallel: false,
  retries: 0,
  reporter: [['list'], ['html', { open: 'never', outputFolder: 'playwright-report' }]],
  outputDir: 'test-results',
  snapshotPathTemplate: `__screenshots__/${env.snapshotSet}/{testFileName}/{arg}{ext}`,
  expect: {
    toHaveScreenshot: {
      animations: 'disabled',
      caret: 'hide',
      scale: 'css',
      // Strict on purpose: a small colour change on a few pixels of text or a
      // slightly different background must fail. Baselines are only valid for
      // the machine and browser build that made them.
      maxDiffPixels: 0,
      threshold: 0.02,
    },
  },
  use: {
    baseURL: env.baseURL,
    ignoreHTTPSErrors: true,
    viewport: { width: 1280, height: 900 },
    deviceScaleFactor: 1,
    colorScheme: 'light',
    reducedMotion: 'reduce',
    trace: 'retain-on-failure',
  },
});
