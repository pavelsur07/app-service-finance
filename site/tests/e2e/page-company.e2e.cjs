// Браузерный тест привязки страницы к компании (assets/page_company.js). Запуск из site/:
//   docker run --rm -e NODE_PATH=/usr/src/app/node_modules -v $PWD:/site -w /site \
//     --entrypoint node zenika/alpine-chrome:with-puppeteer tests/e2e/page-company.e2e.cjs
const http = require('http');
const fs = require('fs');
const path = require('path');
const puppeteer = require('puppeteer');

const COMPANY = '0190f2a4-0000-7000-8000-000000000001';
const MODULE = fs.readFileSync(path.resolve(__dirname, '../../assets/page_company.js'));
const PAGE = `<!DOCTYPE html><body><div class="page" data-page-company="${COMPANY}">
  <form id="native" method="post" action="/save"><input name="name" value="x"><button>Сохранить</button></form>
  <form id="filter" method="get" action="/list"><input name="q" value="x"><button>Найти</button></form>
</div><script type="module" src="/page_company.js"></script></body>`;

let writes = [];
const server = http.createServer((req, res) => {
  if (req.url === '/page_company.js') { res.writeHead(200, { 'Content-Type': 'text/javascript' }); res.end(MODULE); return; }
  let body = '';
  req.on('data', (chunk) => { body += chunk; });
  req.on('end', () => {
    if (req.method === 'POST') writes.push({ url: req.url, header: req.headers['x-page-company'], body });
    if (req.url === '/rejected') {
      res.writeHead(409, { 'Content-Type': 'application/json' });
      res.end(JSON.stringify({ error: { code: 'company_changed', message: 'Страница открыта для другой компании.' } }));
      return;
    }
    res.writeHead(200, { 'Content-Type': 'text/html' });
    res.end(PAGE);
  });
});

(async () => {
  await new Promise((r) => server.listen(0, '127.0.0.1', r));
  const base = `http://127.0.0.1:${server.address().port}`;
  const browser = await puppeteer.launch({ executablePath: '/usr/bin/chromium-browser', args: ['--no-sandbox', '--disable-dev-shm-usage'] });
  const p = await browser.newPage();
  let failed = 0;
  const check = (name, ok) => { console.log(`${ok ? 'ok  ' : 'FAIL'} ${name}`); if (!ok) failed += 1; };
  const open = async () => { writes = []; await p.goto(`${base}/`, { waitUntil: 'networkidle0' }); };
  const field = `_page_company=${COMPANY}`;

  for (const [name, send] of [
    ['кнопка', (form) => form.querySelector('button').click()],
    ['requestSubmit()', (form) => form.requestSubmit()],
    ['submit()', (form) => form.submit()],
  ]) {
    await open();
    await Promise.all([p.waitForNavigation(), p.$eval('#native', send)]);
    check(`POST-форма, ${name}: компания в поле`, writes.length === 1 && writes[0].body.includes(field) && writes[0].body.includes('name=x'));
  }

  await open();
  await Promise.all([p.waitForNavigation(), p.$eval('#filter button', (button) => button.click())]);
  check('GET-форма: адрес без компании', p.url() === `${base}/list?q=x`);

  await open();
  await p.evaluate(() => fetch('/save', { method: 'POST', body: new FormData(document.getElementById('native')) }));
  check('fetch с FormData формы: поле и заголовок', writes[0]?.header === COMPANY && writes[0].body.includes('_page_company'));
  await p.evaluate(() => fetch(new Request('/save', { method: 'POST', body: '{}' })));
  check('fetch с Request: заголовок и тело', writes[1]?.header === COMPANY && writes[1].body === '{}');

  const code = await p.evaluate(async () => {
    await fetch('/rejected', { method: 'POST' });
    return (await (await fetch('/rejected', { method: 'POST' })).json()).error.code;
  });
  const notices = await p.$$eval('[data-page-company-rejected]', (nodes) => nodes.map((node) => node.textContent));
  check('отказ: одна плашка с причиной, ответ доступен вызвавшему', code === 'company_changed' && notices.length === 1 && notices[0].includes('Страница открыта для другой компании.'));

  await browser.close();
  server.close();
  process.exit(failed ? 1 : 0);
})().catch((error) => { console.error(error); process.exit(1); });
