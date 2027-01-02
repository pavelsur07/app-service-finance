const assert = require('node:assert/strict');
const { testIsland } = require('./test-island.cjs');

const tags = [{ id: 'a', name: 'Лето' }, { id: 'b', name: 'Осень' }];
const report = { defaultFrom: '2026-01-01', defaultTo: '2026-01-31', companyId: 'company', channelLabels: { wb: 'WB' },
  tags, pages: {}, maxDays: 366, maxSkus: 2, routes: { api: '/report', skus: '/skus' } };
let loads = 0;
let link = { money_account_id: 'r', import_from: null };
const linkRequests = [];
function api(url, body, method) {
  if (url.pathname === '/api/onec/connections/one/bank-accounts/bank/link') {
    assert.equal(method, 'PUT');
    link = typeof body === 'string' ? JSON.parse(body) : body;
    linkRequests.push(link);
    return {};
  }
  assert.equal(method, 'GET');
  if (url.pathname === '/api/partners') return { participant: true, manager: true, clients: [], companies: {}, stats: {},
    team: { first: 'user1', second: 'user2' }, invites: [], proposals: [], events: [], assignments: {} };
  if (url.pathname === '/api/onec/connections/one') return {
    connection: { status: 'connected', last_handshake_at: null, last_success_at: null }, packages: [],
    organizations: tags.map(t => ({ ...t, present: true, export_allowed: t.id === 'a' })),
    bank_accounts: [{ id: 'bank', number: '12345678', currency: 'RUB', present: true, ...link }],
    money_accounts: [{ id: 'r', name: 'Основной', number: '12345678', currency: 'RUB', last_operation_date: null },
      { id: 'h', name: 'С историей', number: null, currency: 'RUB', last_operation_date: '2026-12-31' },
      { id: 'd', name: 'Долларовый', number: '22223333', currency: 'USD', last_operation_date: null }],
  };
  if (url.pathname === '/listings') {
    assert.equal(url.searchParams.get('q'), '42');
    return { items: [{ id: 'product', channel: 'wb', sku: '42', title: 'Товар 42' }] };
  }
  if (url.pathname === '/skus') {
    loads++;
    if (loads === 3) return { status: 500 };
    return { items: Array.from({length: 230}, (_, i) => ({ value: 'sku' + i, sku: String(i), channel: 'wb', name: 'Товар ' + i })) };
  }
  return { status: 500 };
}

testIsland(api, async ({ page, open, clickText }) => {
  const panel = '.vf-reference-window';
  const option = id => panel + ' [role=option][value="' + id + '"]';
  const click = async selector => (await page.waitForSelector(selector)).click();
  const ids = async () => page.$$eval(panel + ' [role=option]:not([value=""])', rows => rows.map(row => row.value));
  const close = async () => {
    await page.keyboard.press('Escape');
    await page.waitForSelector(panel, {hidden: true});
  };
  async function check(width) {
    await page.waitForSelector(panel);
    await page.waitForFunction((selector, width) => {
      const r = document.querySelector(selector).getBoundingClientRect();
      return r.width === Math.min(400, width) && r.top >= 0 && r.left >= 0 && r.right <= width && r.bottom <= innerHeight &&
        (width >= 768 || r.height === innerHeight);
    }, {}, panel, width);
  }
  await open('onec_connection_page', 'onec-connection', {connectionId: 'one', name: '1С', canWrite: true});
  assert.equal(await page.$eval('button[aria-label^="Денежный счёт"]', el => el.offsetWidth), 400);
  await click('button[aria-label^="Денежный счёт"]');
  await check(1440);
  assert.deepEqual(await ids(), ['r','h','d']);
  assert.ok(await page.$eval('[value="d"][role=option]', el => el.disabled && el.innerText.includes('3333 · USD · Нужна валюта RUB')));
  await click(option('r'));
  assert.equal(await page.$('button[type=submit]'), null);
  // Счёт с историей: дата предложена, более ранняя — с предупреждением, пустая не отправляется.
  const start = 'input[type=date]';
  const hint = () => page.$eval(start, el => document.getElementById(el.getAttribute('aria-describedby')).innerText);
  const setStart = value => page.$eval(start, (el, next) => {
    Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value').set.call(el, next);
    el.dispatchEvent(new Event('input', { bubbles: true }));
  }, value);
  await click('button[aria-label^="Денежный счёт"]');
  await click(option('h'));
  await page.waitForSelector(panel, {hidden: true});
  assert.equal(await page.$eval(start, el => el.value), '2027-01-01');
  assert.match(await hint(), /раньше этой даты не загружаются/);
  await setStart('2026-12-01');
  assert.match(await hint(), /до 31\.12\.2026 не из 1С.*задвоить/);
  await setStart('');
  assert.match(await hint(), /Укажите дату начала/);
  await click('button[type=submit]');
  assert.equal(linkRequests.length, 0);
  await setStart('2027-01-01');
  await click('button[type=submit]');
  await page.waitForFunction(() => document.body.innerText.includes('привязан.') && !document.querySelector('button[type=submit]'));
  assert.deepEqual(linkRequests, [{ money_account_id: 'h', import_from: '2027-01-01' }]);
  assert.equal(await page.$eval(start, el => el.value), '2027-01-01');
  await click('button[aria-label="Организации"]');
  assert.deepEqual(await ids(), ['a','b']);
  await click(option('b'));
  await clickText('Применить');
  assert.equal(await page.$$eval('#onec-organizations + table tbody tr, .table-responsive tbody tr', rows => rows.length), 1);
  await open('onec_documents_page', 'onec-documents', {connectionId: 'a', lastPeriods: {invoices: null},
    connections: tags.map(t => ({...t, disabled: t.id === 'b'}))});
  await clickText('Подключение: Лето');
  assert.deepEqual(await ids(), ['a','b']);
  assert.ok(await page.$eval('[value="b"][role=option]', el => !el.disabled && el.innerText.includes('отключено')));
  await click(option('a'));
  await open('partners', 'partners', {}, '?view=companies&employee=second');
  await page.waitForSelector('button[aria-label="Исполнитель"]');
  assert.equal(await page.$eval('button[aria-label="Исполнитель"]', el => el.offsetWidth), 400);
  assert.equal(await page.$eval('button[aria-label="Исполнитель"]', el =>
    document.getElementById(el.getAttribute('aria-describedby'))?.innerText), 'user2');
  await click('button[aria-label="Исполнитель"]');
  assert.deepEqual(await ids(), ['first','second']);
  await close();
  assert.equal(await page.$eval('input[name=employee]', el => new FormData(el.form).get('employee')), 'second');
  await open('partners', 'partners', {}, '?view=team');
  for (const [label, id] of [['От кого','first'], ['Кому','second']]) {
    const selector = 'button[aria-label="' + label + '"]';
    await click(selector);
    assert.equal(await page.$eval(selector, el => el.offsetWidth), 400);
    await check(1440);
    assert.deepEqual(await ids(), ['first','second']);
    await click(option(id));
  }
  await open('marketplace_sales_plan_page', 'marketplace-sales-plan-report', report, '?skus[]=sku229');
  assert.equal(loads, 0);
  await clickText('SKU: 1');
  await check(1440);
  await page.waitForSelector(option('sku229'));
  assert.equal((await ids())[0], 'sku229');
  await page.$eval('[data-reference-list]', el => { el.scrollTop = el.scrollHeight; });
  await page.waitForSelector(option('sku75'));
  await click(option('sku75'));
  await click(option('sku76'));
  assert.ok(await page.$(panel + ' .btn-primary:disabled'));
  await click(option('sku76'));
  await clickText('Применить');
  await page.waitForFunction(() => new URL(location.href).searchParams.has('skus[]', 'sku75'));
  assert.deepEqual(new URL(page.url()).searchParams.getAll('skus[]'), ['sku229','sku75']);
  assert.equal(loads, 1);
  await clickText('SKU: 2');
  await page.type('input[aria-label="Найти SKU"]', 'Товар 228');
  await page.waitForSelector(option('sku228'));
  assert.deepEqual(await ids(), ['sku228']);
  await clickText('Применить');
  assert.deepEqual(new URL(page.url()).searchParams.getAll('skus[]'), ['sku229','sku75']);
  await clickText('SKU: 2');
  await page.waitForSelector(panel + ' [role=alert]');
  await clickText('Сбросить');
  assert.ok(await page.$(panel + ' .btn-primary:enabled'));
  await clickText('Применить');
  await page.waitForFunction(() => !new URL(location.href).searchParams.has('skus[]'));
  await page.setViewport({ width: 390, height: 600 });
  await clickText('Теги');
  await check(390);
  assert.deepEqual(await ids(), ['a','b']);
  await click(option('a'));
  await clickText('Применить');
  await page.waitForFunction(() => new URL(location.href).searchParams.has('tags[]'));
  assert.deepEqual(new URL(page.url()).searchParams.getAll('tags[]'), ['a']);
  await open('marketplace_sales_plan_page', 'marketplace-sales-plan-report', report, '?tags[]=old');
  await clickText('Теги: 1');
  await clickText('Применить');
  await clickText('Теги: 1');
  assert.deepEqual(new URL(page.url()).searchParams.getAll('tags[]'), ['old']);
  await click(option('b'));
  await clickText('Применить');
  await page.waitForFunction(() => new URL(location.href).searchParams.has('tags[]', 'b'));
  assert.deepEqual(new URL(page.url()).searchParams.getAll('tags[]'), ['b']);
  await open('marketplace_economics_sku_page', 'marketplace-economics-sku', {...report, categories: tags});
  await clickText('Категория');
  await check(390);
  assert.deepEqual(await ids(), ['none','a','b']);
  await click(option('none'));
  await clickText('Применить');
  await page.waitForFunction(() => new URL(location.href).searchParams.has('category[]'));
  assert.deepEqual(new URL(page.url()).searchParams.getAll('category[]'), ['none']);
  await clickText('Теги');
  await click(option('a'));
  await click('input[name=tags_mode]:not(:checked)');
  await close();
  await clickText('Теги');
  assert.equal(await page.$(panel + ' [aria-checked=true]'), null);
  assert.ok(await page.$eval('input[name=tags_mode]', el => el.checked));
  await click(option('b'));
  await click('input[name=tags_mode]:last-of-type:not(:checked)');
  await clickText('Применить');
  await page.waitForFunction(() => new URL(location.href).searchParams.has('tags_mode'));
  assert.equal(new URL(page.url()).searchParams.get('tags_mode'), 'all');
  await open('marketplace_economics_self_buyouts_page', 'marketplace-economics-self-buyouts',
    {...report, canWrite: true, today: report.defaultTo, routes: {list: '/list', hints: '/hints', listings: '/listings', sales: '/sales'}});
  await clickText('Добавить');
  await click('button[aria-label="Товар"]');
  await check(390);
  assert.ok(!await page.$eval(panel, el => el.innerText.includes('Товар не найден')));
  await page.type('input[aria-label="Поиск товара"]', '42');
  await click(option('product'));
  assert.equal(await page.$eval('button[aria-label="Товар"]', el => el.value), 'product');
});
