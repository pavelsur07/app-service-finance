// Браузерный тест «Проверки статей ДДС» без перезагрузки (assets/pages/cash_category_review.js). Запуск из site/:
//   docker run --rm -e NODE_PATH=/usr/src/app/node_modules -v $PWD:/site -w /site \
//     --entrypoint node zenika/alpine-chrome:with-puppeteer tests/e2e/cash-category-review.e2e.cjs
const http = require('http');
const fs = require('fs');
const path = require('path');
const puppeteer = require('puppeteer');

const ROOT = path.resolve(__dirname, '../..');
let decided; // ID решённых строк
let failing; // строка, решение которой сервер не принимает (500)
let posts;
let loads;

const row = (id) => {
  const form = `<form method="post" action="/verdict" data-review-decision><input type="hidden" name="_token" value="t${decided.size}"><input type="hidden" name="id" value="${id}"><button type="submit">Решить ${id}</button></form>`;
  return `<tr id="tx-${id}" class="vf-review-row${decided.has(id) ? ' vf-review-row--decided' : ''}"><td class="vf-review-verdict">${decided.has(id) ? 'решено' : form}</td></tr>`;
};
const card = (rows) => `<div class="vf-category-review" data-show="pending"><span class="vf-review-progress">${decided.size} из 4</span>
  <button class="vf-review-close"${decided.size < 4 ? ' disabled' : ''}>Закрыть</button><form><input type="hidden" name="_token" value="t${decided.size}"></form><div data-review-groups></div><table><tbody>${rows.map(row).join('')}</tbody></table></div>
  <div class="vf-review-totals">Итоги ${decided.size}</div>`;

const server = http.createServer((req, res) => {
  if (req.url === '/') {
    loads += 1;
    const shell = fs.readFileSync(path.join(__dirname, 'cash-category-review.html'), 'utf8');
    res.writeHead(200, { 'Content-Type': 'text/html' });
    res.end(shell.replace('<body>', `<body>${card(['1', '2', '3', '4'].filter((id) => !decided.has(id)))}`));
    return;
  }
  if (req.url === '/verdict') {
    let body = '';
    req.on('data', (chunk) => { body += chunk; });
    req.on('end', () => {
      const id = /name="id"\r\n\r\n(\d)/.exec(body)?.[1];
      posts.push({ id, token: /name="_token"\r\n\r\n(\S+)/.exec(body)?.[1], partial: body.includes('name="partial"') });
      setTimeout(() => {
        if (id === failing) { res.writeHead(500); res.end('сбой'); return; }
        decided.add(id);
        res.writeHead(200, { 'Content-Type': 'text/html' });
        res.end(card([id]));
      }, 100);
    });
    return;
  }
  const file = path.resolve(ROOT, req.url.replace(/^\//, ''));
  if (!file.startsWith(ROOT) || !fs.existsSync(file)) { res.writeHead(404); res.end(); return; }
  res.writeHead(200, { 'Content-Type': 'text/javascript' });
  fs.createReadStream(file).pipe(res);
});

(async () => {
  await new Promise((r) => server.listen(0, '127.0.0.1', r));
  const browser = await puppeteer.launch({ executablePath: '/usr/bin/chromium-browser', args: ['--no-sandbox', '--disable-dev-shm-usage'] });
  const p = await browser.newPage();
  const errs = [];
  p.on('pageerror', (e) => errs.push(e.message));
  const open = async () => {
    decided = new Set(); failing = null; posts = []; loads = 0;
    await p.goto(`http://127.0.0.1:${server.address().port}/`, { waitUntil: 'networkidle0' });
    await p.waitForFunction(() => window.ready === true);
  };
  const click = (ids) => p.evaluate((list) => list.forEach((id) => document.querySelector(`#tx-${id} button`).click()), ids);
  const isDecided = (id) => p.waitForFunction((i) => document.querySelector(`#tx-${i}.vf-review-row--decided`), { timeout: 5000 }, id);

  let failed = 0;
  let passed = 0;
  const t = async (name, fn) => {
    let r;
    try { await open(); r = await fn(); } catch (e) { r = e.message; }
    if (r === true) { passed += 1; console.log('OK  ', name); } else { failed += 1; console.log('FAIL', name, r); }
  };

  await t('решение меняет строку, счётчик и итоги без перезагрузки', async () => {
    await click(['1']);
    await isDecided('1');
    const s = await p.evaluate(() => [document.querySelector('.vf-review-progress').textContent, document.querySelector('.vf-review-totals').textContent, document.querySelectorAll('.vf-review-row').length].join());
    return (s === '1 из 4,Итоги 1,4' && loads === 1 && posts[0].partial) || `${s} ${loads}`;
  });
  await t('двойное нажатие уходит один раз', async () => {
    await p.evaluate(() => { const f = document.querySelector('#tx-1 form'); f.requestSubmit(); f.requestSubmit(); });
    await isDecided('1');
    return posts.length === 1 || posts.length;
  });
  await t('строки, которых ответ не касался, получают новый токен', async () => {
    await click(['1']);
    await isDecided('1');
    await p.evaluate(() => document.querySelectorAll('input[name="_token"]').forEach((i) => { i.value = 'старый'; }));
    await click(['2']);
    await isDecided('2');
    const token = await p.$eval('#tx-3 input[name="_token"]', (n) => n.value);
    return token === 't2' || token;
  });
  await t('сбой одного решения не теряет остальные', async () => {
    failing = '2';
    await click(['1', '2', '3']);
    await isDecided('3');
    const s = await p.evaluate(() => [...document.querySelectorAll('.vf-review-row')].map((r) => r.matches('.vf-review-row--decided')).join());
    const alert = await p.$eval('#tx-2 [role="alert"]', (n) => n.textContent);
    return (s === 'true,false,true,false' && alert.includes('Не удалось') && loads === 1) || `${s} ${loads}`;
  });
  await t('страница решена целиком — перезагрузка после последнего ответа', async () => {
    await click(['1', '2', '3', '4']);
    await p.waitForFunction(() => document.querySelectorAll('.vf-review-row').length === 0 && window.ready === true, { timeout: 5000 });
    return (posts.length === 4 && loads === 2) || `${posts.length} ${loads}`;
  });
  await t('ошибок на странице нет', async () => errs.length === 0 || errs.join('; '));

  await browser.close();
  server.close();
  console.log(`${passed} passed, ${failed} failed`);
  process.exit(failed ? 1 : 0);
})();
