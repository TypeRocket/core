// Settings for the UI tests, read from the environment. See README.md.
const path = require('path');

// Root project: vendor/typerocket/core/tests/ui -> five levels up.
const root = process.env.TR_UI_ROOT || path.resolve(__dirname, '../../../../..');

module.exports = {
  root,
  baseURL: process.env.TR_UI_BASE_URL || 'http://localhost:8080',

  // How to run WP-CLI against the test site, from the root project.
  wp: process.env.TR_UI_WP || 'docker compose exec -T php wp --allow-root --path=/var/www/html/wordpress',

  // Admin colour schemes to test. One test user is made for each.
  schemes: (process.env.TR_UI_SCHEMES || 'modern,fresh,coffee,midnight').split(',').map((s) => s.trim()).filter(Boolean),

  // Optional: serve these CSS files instead of what the site has, to compare
  // two builds without touching the site. A folder holding dev.css and
  // redactor.css, and a path to a core.css.
  proCssDir: process.env.TR_UI_PRO_CSS_DIR || '',
  coreCss: process.env.TR_UI_CORE_CSS || '',

  // Baselines are kept per set, so two core.css builds do not share them.
  snapshotSet: process.env.TR_UI_SNAPSHOT_SET || 'default',

  authDir: path.join(__dirname, '.auth'),
};
