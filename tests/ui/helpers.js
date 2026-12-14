const fs = require('fs');
const path = require('path');
const env = require('./env');

// Serve CSS builds from disk when TR_UI_PRO_CSS_DIR / TR_UI_CORE_CSS are set.
async function serveCssOverrides(page) {
  const files = {};

  if (env.proCssDir) {
    files['dev.css'] = path.join(env.proCssDir, 'dev.css');
    files['redactor.css'] = path.join(env.proCssDir, 'redactor.css');
  }

  if (env.coreCss) {
    files['core.css'] = env.coreCss;
  }

  for (const [name, file] of Object.entries(files)) {
    const body = fs.readFileSync(file, 'utf8');

    await page.route(new RegExp(`/typerocket/css/${name.replace('.', '\\.')}(\\?.*)?$`), (route) =>
      route.fulfill({ status: 200, contentType: 'text/css', body })
    );
  }
}

// Collect JavaScript errors so a test can fail on them.
function watchForErrors(page) {
  const errors = [];

  page.on('pageerror', (error) => errors.push(error.message));

  return errors;
}

// The computed value of some CSS properties for an element, by selector.
async function computed(page, selector, properties, pseudo = null) {
  return page.evaluate(
    ([sel, props, ps]) => {
      const el = document.querySelector(sel);

      if (!el) return null;

      const style = getComputedStyle(el, ps);

      return Object.fromEntries(props.map((p) => [p, style.getPropertyValue(p).trim()]));
    },
    [selector, properties, pseudo]
  );
}

module.exports = { serveCssOverrides, watchForErrors, computed };

// A picture of the area covering several elements at once. Use it when part of
// a control is drawn outside its own box, like an open dropdown.
async function clipAround(page, selectors, pad = 6) {
  const boxes = [];

  for (const selector of selectors) {
    const box = await page.locator(selector).first().boundingBox();

    if (box) boxes.push(box);
  }

  const x1 = Math.max(0, Math.min(...boxes.map((b) => b.x)) - pad);
  const y1 = Math.max(0, Math.min(...boxes.map((b) => b.y)) - pad);
  const x2 = Math.max(...boxes.map((b) => b.x + b.width)) + pad;
  const y2 = Math.max(...boxes.map((b) => b.y + b.height)) + pad;

  return { x: Math.round(x1), y: Math.round(y1), width: Math.round(x2 - x1), height: Math.round(y2 - y1) };
}

module.exports.clipAround = clipAround;
