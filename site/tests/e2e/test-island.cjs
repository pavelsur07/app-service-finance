// Из site/ после npm run build, для каждого доступного сценария:
// for scenario in tests/e2e/*-react.e2e.cjs; do
// docker run --rm --network none -e NODE_PATH=/usr/src/app/node_modules -v "$PWD/public/build:/site/public/build:ro" \
//   -v "$PWD/tests/e2e:/site/tests/e2e:ro" --entrypoint node zenika/alpine-chrome:with-puppeteer "/site/$scenario" || exit 1
// done
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const puppeteer = require('puppeteer');
const build = path.resolve(__dirname, '../../public/build');
const entries = require(path.join(build, '.vite/entrypoints.json')).entryPoints;

/** Настоящая сборка Vite, все HTTP-запросы остаются внутри теста. */
exports.testIsland = async (api, scenario) => {
  const browser = await puppeteer.launch({ executablePath: '/usr/bin/chromium-browser', args: ['--no-sandbox'] });
  try {
    const page = await browser.newPage();
    const errors = [];
    let html;
    page.setDefaultTimeout(5000);
    page.on('pageerror', e => errors.push(e.message));
    page.on('console', message => { if (message.text().includes('[ErrorBoundary')) errors.push(message.text()); });
    await page.setViewport({ width: 1440, height: 900 });
    await page.setRequestInterception(true);
    page.on('request', async req => {
      const url = new URL(req.url());
      if (req.isNavigationRequest()) return req.respond({ contentType: 'text/html; charset=utf-8', body: html });
      if (/^\/build\/assets\/[\w.-]+\.(js|css)$/.test(url.pathname)) {
        const file = path.join(build, 'assets', path.basename(url.pathname));
        return req.respond({ contentType: file.endsWith('.js') ? 'text/javascript' : 'text/css', body: fs.readFileSync(file) });
      }
      if (!['fetch', 'xhr'].includes(req.resourceType())) return req.abort();
      const data = api(url, req.postData() ? JSON.parse(req.postData()) : undefined, req.method());
      if (data === undefined) errors.push('Неожиданный запрос ' + url.pathname);
      return req.respond({ status: data === undefined ? 404 : Number.isInteger(data.status) && data.status >= 400 ? data.status : 200,
        contentType: 'application/json', body: JSON.stringify(data ?? {}) });
    });
    const open = async (entry, name, props, search = '', screen = '') => {
      const css = ['design_tokens', 'vf_custom_classes', 'legacy_app', entry].flatMap(k => entries[k].css);
      html = '<!doctype html><meta charset="utf-8">' + css.map(href => '<link rel="stylesheet" href="' + href + '">').join('') +
        `<main data-page="${screen}" data-island="${name}" data-props='${JSON.stringify(props).replaceAll("'", '&#39;')}'></main>` +
        `<script type="module" src="${entries[entry].js[0]}"></script>`;
      await page.goto('http://localhost/' + name + search);
      await page.waitForSelector('[data-mounted="1"]');
    };
    const clickText = async text => {
      const button = await page.waitForFunction(label => [...document.querySelectorAll('button')]
        .find(el => el.innerText.trim() === label && !el.disabled && el.offsetWidth), {}, text);
      await button.click();
    };
    try {
      await scenario({ page, open, clickText });
      assert.deepEqual(errors, []);
    } catch (error) {
      console.error(errors, await page.evaluate(() => document.body.innerText.slice(-450)));
      throw error;
    }
    console.log('OK', new URL(page.url()).pathname);
  } finally {
    await browser.close();
  }
};
