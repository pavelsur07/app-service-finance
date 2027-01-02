// Браузерный тест собранного React-журнала «Документы ОПиУ» с локальным HTTP fixture.
// После npm run build из site/:
//   docker run --rm -e NODE_PATH=/usr/src/app/node_modules -v "$PWD:/site" -w /site \
//     --entrypoint node zenika/alpine-chrome:with-puppeteer tests/e2e/documents-journal.e2e.cjs
const assert = require('node:assert/strict');
const http = require('node:http');
const fs = require('node:fs');
const path = require('node:path');
const puppeteer = require('puppeteer');

const PUBLIC = path.resolve(__dirname, '../../public');
const entrypoints = JSON.parse(fs.readFileSync(path.join(PUBLIC, 'build/.vite/entrypoints.json'), 'utf8')).entryPoints;
const choices = {
  types: [{ id: 'OTHER', label: 'Прочее' }], statuses: [{ id: 'ACTIVE', label: 'Активен' }],
  projects: [{ id: 'group', label: 'Группа проектов', hint: null, level: 1, selectable: false }, { id: 'child', label: 'Проект лист', hint: null, level: 2, selectable: true }], responsibilityCenters: [], counterparties: [], categories: [{ id: 'cat', name: 'Расходы', parentId: null }],
};
const docs = Array.from({ length: 23 }, (_, i) => {
  const id = `doc-${i + 1}`;
  const operations = [1, 2].map(n => ({ id: `${id}-${n}`, category: 'Расходы', project: null, responsibilityCenter: null, counterparty: null,
    comment: `Разбивка ${n}`, amount: '25.00', currency: 'RUB', nature: 'EXPENSE', contribution: '25.00', foreign: null, refund: false }));
  return { id, documentId: id, date: '2026-12-01', deletedAt: null, number: `DOC-${String(i + 1).padStart(2, '0')}`,
    description: 'Оплата', type: 'OTHER', typeLabel: 'Прочее', status: 'ACTIVE', statusLabel: 'Активен', cashTransactionId: null,
    violation: false, refund: false, project: null, responsibilityCenter: null, counterparty: null, category: null,
    operationCount: 2, operations, income: '0.00', expense: '50.00', result: '-50.00', currency: 'RUB', foreign: null, rawAmount: null, comment: null };
});
docs[1].refund = true;
docs[1].expense = '-50.00';
docs[1].result = '50.00';
docs[1].operations.forEach(op => { op.contribution = '-25.00'; op.refund = true; });
docs[3].number = 'X'.repeat(81);
// Два валютных документа: рублёвая оценка и валюта без доступного курса.
for (const [index, rate] of [[4, '82.51430000'], [5, null]]) {
  const row = docs[index];
  row.currency = rate === null ? 'USD' : 'RUB';
  row.expense = rate === null ? '100.00' : '8251.43';
  row.result = `-${row.expense}`;
  row.foreign = { currency: 'USD', amount: '-100.00', rate };
  row.operations.forEach((op, i) => {
    op.amount = '50.00'; op.currency = row.currency;
    op.contribution = rate === null ? '50.00' : i === 0 ? '4125.72' : '4125.71';
    op.foreign = { currency: 'USD', amount: '50.00', rate };
  });
}
const mutationRequests = [];
let loads = 0;
let fail = false;
let canWrite = true;
const recentRequests = [];
let holdQuery = null;
let releaseDelayedResponse = null;
let delayedRequestArrived = null;
const routes = { '/documents/': 'index', '/documents/operations': 'operations', '/documents/deleted': 'deleted' };
const api = '/api/finance/documents';
const token = 'test-journal-csrf';
function shell(tab) {
  const props = JSON.stringify({ tab, csrfToken: token, canWrite });
  const entries = ['legacy_app', 'design_tokens', 'vf_custom_classes', 'documents_page'].map(name => entrypoints[name]);
  const css = entries.flatMap(entry => entry.css).map(file => `<link rel="stylesheet" href="${file}">`).join('');
  const js = entrypoints.documents_page.js.map(file => `<script type="module" src="${file}"></script>`).join('');
  return `<!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">${css}</head><body><main class="page-body"><div class="container-xl"><div data-island="finance-documents" data-props='${props}'></div></div></main>${js}</body></html>`;
}
function reply(res, status, data) {
  res.writeHead(status, { 'Content-Type': 'application/json' });
  res.end(data === undefined ? undefined : JSON.stringify(data));
}
const server = http.createServer((req, res) => {
  const url = new URL(req.url, 'http://localhost');
  if (url.pathname === '/api/counterparties/search') {
    recentRequests.push(url.searchParams.get('ids'));
    return reply(res, 200, { first: 'Ромашка', last: 'Клевер' });
  }
  if (routes[url.pathname]) {
    loads++;
    res.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' });
    res.end(shell(routes[url.pathname]));
    return;
  }
  if (url.pathname.startsWith(api) && req.method !== 'GET') {
    const [, id, restore] = /^\/api\/finance\/documents\/([^/]+)(\/restore)?$/.exec(url.pathname) ?? [];
    const row = docs.find(item => item.id === id);
    if (!row || req.headers['x-csrf-token'] !== token) return reply(res, 403, { error: { code: 'forbidden', message: 'Запрещено' } });
    mutationRequests.push({ id, method: req.method, restore: Boolean(restore) });
    row.deletedAt = restore ? null : '2026-12-18 00:00:00';
    return reply(res, 204);
  }
  if (url.pathname.startsWith(api)) {
    if (fail) return reply(res, 500, { error: { code: 'failed', message: 'Тестовый сбой' } });
    const deleted = url.pathname.endsWith('/deleted');
    const operations = url.pathname.endsWith('/operations');
    const q = url.searchParams.get('q');
    const filters = Object.fromEntries(['q', 'dateFrom', 'dateTo', 'direction', 'type', 'status', 'number', 'counterpartyId', 'projectDirection', 'responsibilityCenter', 'category', 'amountFrom', 'amountTo'].map(key => [key, url.searchParams.get(key)]));
    filters.includeChildren = url.searchParams.get('includeChildren') === '1';
    const selected = docs.filter(row => Boolean(row.deletedAt) === deleted && (!q || row.number.includes(q)));
    const rows = operations ? selected.flatMap(row => row.operations.map(op => ({ ...row, id: op.id, operations: [], rawAmount: op.amount, category: op.category, income: null, expense: op.contribution, result: null, comment: op.comment, currency: op.currency, foreign: op.foreign, refund: op.refund }))) : selected;
    const limit = Number(url.searchParams.get('limit') ?? 20);
    const page = Math.min(Number(url.searchParams.get('page') ?? 1), Math.max(1, Math.ceil(rows.length / limit)));
    const expense = selected.filter(row => row.currency === 'RUB').reduce((total, row) => total + Number(row.expense), 0);
    const foreignExpense = selected.filter(row => row.foreign !== null).reduce((total, row) => total - Number(row.foreign.amount), 0);
    const data = { items: rows.slice((page - 1) * limit, page * limit), total: rows.length, page, limit, filters, choices, categoryId: null,
      totals: deleted ? null : { documents: selected.length, operations: selected.length * 2, income: '0.00', expense: expense.toFixed(2), result: (-expense).toFixed(2), hasUnconverted: selected.some(row => row.foreign?.rate === null), others: foreignExpense ? [{ currency: 'USD', income: '0.00', expense: foreignExpense.toFixed(2), result: (-foreignExpense).toFixed(2) }] : [] } };
    if (holdQuery !== null && q === holdQuery) {
      releaseDelayedResponse = () => reply(res, 200, data);
      delayedRequestArrived();
      return;
    }
    return reply(res, 200, data);
  }
  const file = path.resolve(PUBLIC, `.${url.pathname}`);
  if (!file.startsWith(`${PUBLIC}${path.sep}`) || !fs.existsSync(file) || !fs.statSync(file).isFile()) return reply(res, 404);
  const type = { '.js': 'application/javascript', '.css': 'text/css', '.woff2': 'font/woff2' }[path.extname(file)];
  res.writeHead(200, type ? { 'Content-Type': type } : {});
  fs.createReadStream(file).pipe(res);
});

(async () => {
  await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
  const browser = await puppeteer.launch({ executablePath: '/usr/bin/chromium-browser', args: ['--no-sandbox', '--disable-dev-shm-usage'] });
  try {
    const p = await browser.newPage();
    const errors = [];
    p.on('pageerror', error => errors.push(error.message));
    const origin = `http://127.0.0.1:${server.address().port}`;
    await p.setViewport({ width: 1440, height: 900 });
    await p.goto(`${origin}/documents/`);
    const waitText = text => p.waitForFunction(value => document.querySelector('[data-island="finance-documents"]').innerText.includes(value), {}, text);
    const clickText = async (selector, text) => {
      await p.waitForFunction((sel, value) => [...document.querySelectorAll(sel)].some(el => el.textContent.trim() === value), {}, selector, text);
      await p.evaluate((sel, value) => [...document.querySelectorAll(sel)].find(el => el.textContent.trim() === value).click(), selector, text);
    };
    await waitText('DOC-01');
    const textOf = selector => p.$eval(selector, el => el.textContent.replace(/\s+/gu, ' ').trim());
    const rub = '[data-document-row="doc-1"]';
    const foreign = '[data-document-row="doc-5"]';
    const unconverted = '[data-document-row="doc-6"]';
    const refundResult = '[data-document-row="doc-2"]';
    assert.equal(await textOf(`${rub} .vf-doc__total`), '−50,00');
    assert.equal(await textOf(`${foreign} .vf-doc__total > .vf-amount`), '−8 251,43');
    assert.equal(await textOf(`${foreign} [data-fx]`), '−100,00 $ × 82,5143');
    assert.match(await textOf(`${unconverted} .vf-doc__total`), /−100,00 \$.*нет курса ЦБ, в итог не входит/);
    assert.equal(await textOf(`${refundResult} .vf-doc__total`), '50,00');
    assert.equal(await textOf(`${refundResult} > tr:first-child > td:nth-last-child(3)`), '−50,00');
    assert.equal(await textOf(`${refundResult} [data-refund]`), 'Возврат');
    assert.match(await textOf('.vf-docs__totals'), /в рублёвый итог они не вошли/);
    console.log('OK: рубли, валютная оценка, отсутствие курса и знак возврата');

    await p.evaluate(() => {
      Object.assign(document.body.dataset, { pageCompany: 'company', pageUser: 'user' });
      localStorage.setItem('reference:user:company:counterparties', JSON.stringify(['last', 'missing', 'first']));
    });
    await clickText('button.vf-ops-pill', 'Контрагент');
    await p.waitForSelector('.vf-reference-window [value="first"]', { timeout: 3000 });
    assert.deepEqual(recentRequests, ['last,missing,first']);
    assert.deepEqual(await p.$$eval('.vf-reference-window [role="option"]', els => els.filter(e => e.value).map(e => e.textContent.trim())), ['Клевер', 'Ромашка']);
    assert.equal(await textOf('.vf-reference-window .dropdown-header'), 'Недавние');
    await p.keyboard.press('Escape');
    await clickText('button.vf-ops-pill', 'Проект');
    const projectDialog = '[role="dialog"][aria-label="Фильтр: Проект"]';
    const group = `${projectDialog} [role="treeitem"][value="group"]`;
    const child = `${projectDialog} [role="treeitem"][value="child"]`;
    await p.waitForSelector(child);
    assert.equal(await textOf(group + ' > span'), 'Группа проектов');
    assert.equal(await textOf(child + ' > span'), 'Проект лист');
    assert.equal(await p.$eval(child, el => el.getAttribute('aria-level')), '2');
    const indent = selector => p.$eval(selector, el => parseFloat(getComputedStyle(el.parentElement).paddingLeft));
    assert.equal(await indent(child) - await indent(group), 22);
    await p.click(group);
    await p.waitForSelector(child, { hidden: true });
    assert.equal(new URL(p.url()).searchParams.get('projectDirection'), null);
    await p.click(group);
    await (await p.waitForSelector(child)).click();
    await p.waitForFunction(() => new URL(location.href).searchParams.get('projectDirection') === 'child');
    await waitText('DOC-01');
    await p.goBack();
    await waitText('DOC-01');
    console.log('OK: группа проектов не выбирается, дочерний проект имеет отступ и применяется');

    // Поиск и Back обновляют строки и URL, сохраняя загруженную оболочку.
    await p.type('input[name="q"]', 'DOC-21');
    await p.keyboard.press('Enter');
    await waitText('DOC-21');
    assert.equal(new URL(p.url()).searchParams.get('q'), 'DOC-21');
    assert.equal(loads, 1);
    await p.goBack();
    await waitText('DOC-01');
    assert.equal(new URL(p.url()).searchParams.get('q'), null);
    assert.equal(loads, 1);
    await p.click('.pagination a[href*="page=2"]');
    await waitText('DOC-23');
    assert.equal(new URL(p.url()).searchParams.get('page'), '2');
    assert.equal(loads, 1);
    await p.goBack();
    await waitText('DOC-01');
    console.log('OK: поиск, история браузера, пагинация без перезагрузки');

    // Сервер получает A и удерживает ответ, B приходит раньше. Запоздалый A не меняет ни строки, ни адрес.
    holdQuery = 'DOC-20';
    const delayed = new Promise(resolve => { delayedRequestArrived = resolve; });
    await p.type('input[name="q"]', holdQuery);
    await p.keyboard.press('Enter');
    let delayTimeout;
    try {
      await Promise.race([delayed, new Promise((_, reject) => { delayTimeout = setTimeout(() => reject(new Error('Запрос A не получен')), 5000); })]);
    } finally { clearTimeout(delayTimeout); }
    await p.click('input[name="q"]');
    await p.keyboard.down('Control');
    await p.keyboard.press('A');
    await p.keyboard.up('Control');
    await p.type('input[name="q"]', 'DOC-23');
    await p.keyboard.press('Enter');
    await waitText('DOC-23');
    const secondUrl = p.url();
    assert.equal(new URL(secondUrl).searchParams.get('q'), 'DOC-23');
    holdQuery = null;
    releaseDelayedResponse();
    await p.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
    assert.equal(p.url(), secondUrl);
    assert.equal(await p.$('[data-document-row="doc-20"]'), null);
    assert.notEqual(await p.$('[data-document-row="doc-23"]'), null);
    await p.goto(`${origin}/documents/`);
    await waitText('DOC-01');
    console.log('OK: поздний ответ A не меняет результат и адрес запроса B');

    // Закреплённая шапка сохраняет видимость колонок, размеры и оформление при прокрутке.
    for (const width of [1024, 1440]) {
      await p.setViewport({ width, height: 768 });
      await p.waitForFunction(expected => {
        const cells = [...document.querySelectorAll('[data-economics-scroll] th.vf-docs-col-meta')];
        return cells.length === 3 && cells.every(cell => (getComputedStyle(cell).display !== 'none') === expected);
      }, {}, width > 1340);
      await p.$eval('[data-economics-scroll] table', table => window.scrollTo(0, window.scrollY + table.getBoundingClientRect().top + 80));
      await p.waitForSelector('.me-fixed-header:not([hidden])', { visible: true });
      const headers = await p.evaluate(() => {
        const cells = selector => [...document.querySelectorAll(selector)].map(cell => ({
          label: cell.textContent.trim(), visible: cell.getClientRects().length > 0,
          width: cell.getBoundingClientRect().width, height: cell.getBoundingClientRect().height,
          background: getComputedStyle(cell).backgroundColor, color: getComputedStyle(cell).color,
        }));
        return { original: cells('[data-economics-scroll] thead th'), fixed: cells('.me-fixed-header:not([hidden]) thead th') };
      });
      assert.deepEqual(headers.fixed.map(({ label, visible }) => ({ label, visible })), headers.original.map(({ label, visible }) => ({ label, visible })));
      for (const [i, cell] of headers.original.entries()) {
        if (!cell.visible) continue;
        assert.ok(Math.abs(cell.width - headers.fixed[i].width) <= 1, `${width}px ${cell.label}: ширина ${cell.width} / ${headers.fixed[i].width}`);
        assert.ok(Math.abs(cell.height - headers.fixed[i].height) <= 1, `${width}px ${cell.label}: высота ${cell.height} / ${headers.fixed[i].height}`);
        assert.equal(cell.background, headers.fixed[i].background, `${width}px ${cell.label}: цвет фона`);
        assert.equal(cell.color, headers.fixed[i].color, `${width}px ${cell.label}: цвет текста`);
      }
      await p.evaluate(() => window.scrollTo(0, 0));
      await p.waitForFunction(() => document.querySelector('.me-fixed-header')?.hidden === true);
    }
    await p.setViewport({ width: 1440, height: 900 });
    console.log('OK: закреплённая шапка, размеры, видимость и цвета при 1024px и 1440px');

    const refund = '[data-document-row="doc-2"]';
    await p.waitForSelector(`${refund} [data-refund]`);
    await p.click(`${refund} button[aria-haspopup="menu"]`);
    assert.equal(await p.$(`[role="menu"] a[href$="/copy"]`), null);
    await p.keyboard.press('Escape');
    const long = '[data-document-row="doc-4"]';
    await p.click(`${long} button[aria-haspopup="menu"]`);
    await clickText('[role="menu"] button', 'Удалить');
    await p.waitForSelector('[role="dialog"] strong');
    assert.equal(await p.$eval('[role="dialog"] strong', el => el.textContent), `№ ${'X'.repeat(78)}…`);
    await clickText('[role="dialog"] button', 'Отмена');
    const first = '[data-document-row="doc-1"]';
    await p.click(`${first} details summary`);
    await p.waitForFunction(row => document.querySelector(row)?.innerText.includes('Разбивка 1'), {}, first);
    await p.click(`${first} button[aria-haspopup="menu"]`);
    await p.waitForSelector(`[role="menu"] a[href$="/copy"]`);
    await clickText('[role="menu"] button', 'Удалить');
    await p.waitForSelector('[role="dialog"]');
    assert.equal(mutationRequests.length, 0);
    await clickText('[role="dialog"] button', 'Отмена');
    assert.equal(mutationRequests.length, 0);
    await p.click(`${first} button[aria-haspopup="menu"]`);
    await clickText('[role="menu"] button', 'Удалить');
    await clickText('[role="dialog"] button', 'Переместить в удалённые');
    await p.waitForFunction(row => !document.querySelector(row), {}, first);
    assert.deepEqual(mutationRequests, [{ id: 'doc-1', method: 'DELETE', restore: false }]);
    await Promise.all([p.waitForNavigation(), p.click('a[href="/documents/deleted"]')]);
    await waitText('DOC-01');
    await clickText('button', 'Восстановить');
    await p.waitForFunction(() => document.querySelector('[role="dialog"]') || !document.body.innerText.includes('DOC-01'));
    if (await p.$('[role="dialog"]')) await clickText('[role="dialog"] button', 'Восстановить');
    await p.waitForFunction(() => !document.body.innerText.includes('DOC-01'));
    assert.deepEqual(mutationRequests.at(-1), { id: 'doc-1', method: 'POST', restore: true });
    console.log('OK: раскрытие операций, подтверждение удаления, отмена и восстановление');

    await Promise.all([p.waitForNavigation(), p.click('a[href="/documents/operations"]')]);
    await waitText('Разбивка 1');
    const convertedOperation = '[data-operation-row="doc-5-1"]';
    const unconvertedOperation = '[data-operation-row="doc-6-1"]';
    const refundOperation = '[data-operation-row="doc-2-1"]';
    assert.match(await textOf(convertedOperation), /4 125,72.*50,00 \$ × 82,5143/);
    assert.match(await textOf(unconvertedOperation), /50,00 \$.*нет курса ЦБ, в итог не входит/);
    assert.match(await textOf(refundOperation), /Возврат.*−25,00/);
    await p.type('input[name="q"]', 'DOC-23');
    await p.keyboard.press('Enter');
    await waitText('DOC-23');
    const target = 'a[href="/documents/?q=DOC-23"]';
    await p.waitForSelector(target);
    await Promise.all([p.waitForNavigation(), p.click(target)]);
    await waitText('DOC-23');
    assert.equal(new URL(p.url()).searchParams.get('q'), 'DOC-23');
    await p.select('#document-limit', '50');
    await p.waitForFunction(() => new URL(location.href).searchParams.get('limit') === '50');
    await waitText('DOC-23');
    assert.equal(new URL(p.url()).searchParams.get('q'), 'DOC-23');
    await p.setViewport({ width: 390, height: 844 });
    assert.equal(await p.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1), true);
    fail = true;
    await p.reload();
    await waitText('Тестовый сбой');
    fail = false;
    await clickText('button', 'Повторить');
    await waitText('DOC-23');
    console.log('OK: вкладка операций, мобильный экран и повтор после ошибки');

    // Режим просмотра: mount получает canWrite=false, сервер данных остаётся тем же.
    canWrite = false;
    docs[22].deletedAt = '2026-12-18 00:00:00';
    await p.setViewport({ width: 1440, height: 900 });
    await p.goto(`${origin}/documents/`);
    await waitText('DOC-01');
    assert.notEqual(await p.$('a[href="/documents/operations/export.json"]'), null);
    assert.equal(await p.$('[data-island="finance-documents"] a[href="/documents/new"]'), null);
    await p.click('[data-document-row="doc-1"] button[aria-haspopup="menu"]');
    await p.waitForSelector('[role="menu"]');
    assert.notEqual(await p.$('[role="menu"] a[href="/documents/doc-1"]'), null);
    assert.equal(await p.$('[role="menu"] [data-document-delete-trigger]'), null);
    assert.equal(await p.$('[role="menu"] a[href$="/edit"]'), null);
    assert.equal(await p.$('[role="menu"] a[href$="/copy"]'), null);
    await p.keyboard.press('Escape');
    await Promise.all([p.waitForNavigation(), p.click('a[href="/documents/operations"]')]);
    await waitText('Разбивка 1');
    assert.notEqual(await p.$('a[href="/documents/operations/export.json"]'), null);
    assert.equal(await p.$('a[href="/documents/new"]'), null);
    await p.click('[data-operation-row="doc-1-1"] button[aria-haspopup="menu"]');
    await p.waitForSelector('[role="menu"]');
    assert.notEqual(await p.$('[role="menu"] a[href="/documents/doc-1"]'), null);
    assert.equal(await p.$('[role="menu"] a[href$="/edit"]'), null);
    await p.keyboard.press('Escape');
    await Promise.all([p.waitForNavigation(), p.click('a[href="/documents/deleted"]')]);
    await waitText('DOC-23');
    assert.equal(await p.$$eval('[data-document-row="doc-23"] button', buttons => buttons.some(button => button.textContent.trim() === 'Восстановить')), false);
    assert.equal(mutationRequests.length, 2);
    assert.deepEqual(errors, []);
    console.log('OK: режим просмотра без создания, удаления и восстановления, с просмотром и выгрузкой');
  } finally {
    await browser.close();
    server.close();
  }
})().catch(error => { console.error(error); server.close(); process.exitCode = 1; });
