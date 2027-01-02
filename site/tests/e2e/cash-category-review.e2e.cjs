// Браузерный сценарий «Проверки статей ДДС» на поднятом стенде (не входит в phpunit).
// Нужны: собранный фронт (npm run build), приложение по адресу SITE_IP (Host: localhost), пользователь
// owner@app.ru/password с правом записи, активный рублёвый счёт, статьи ДДС и два контрагента (их ID — COUNTERPARTIES через запятую), прошлый месяц не закрыт.
// Запуск (Chrome в контейнере, сеть стенда):
//   docker run --rm --network <сеть> -e NODE_PATH=/usr/src/app/node_modules -e SITE_IP=<ip> -e COUNTERPARTIES=<id>,<id> \
//     -v $PWD:/site -v <папка>:/shots -w /site --entrypoint node zenika/alpine-chrome:with-puppeteer \
//     tests/e2e/cash-category-review.e2e.cjs /shots
// Сценарий создаёт операции прошлого месяца и удаляет их, чужие решения отменяет; закрытие месяца не отправляет — гонять на стенде, не на проде.
const crypto = require('crypto');
const path = require('path');
const puppeteer = require('puppeteer');

const { SITE_IP, COUNTERPARTIES } = process.env;
const SHOTS = process.argv[2] || '';
const NOTE = `E2E-${Date.now()}`;
const uuid7 = () => { const time = Date.now().toString(16).padStart(12, '0'); return `${time.slice(0, 8)}-${time.slice(8)}-7${crypto.randomUUID().slice(15)}`; };
const PAGE = '/finance/cash-transactions/review';
const API = '/api/cash/category-review';

(async () => {
  const browser = await puppeteer.launch({
    executablePath: '/usr/bin/chromium-browser',
    ignoreDefaultArgs: ['--hide-scrollbars'],
    args: ['--no-sandbox', '--disable-dev-shm-usage', `--host-resolver-rules=MAP localhost ${SITE_IP}`],
  });
  const p = await browser.newPage();
  await p.setViewport({ width: 1440, height: 1000 });
  p.setDefaultTimeout(10000);
  const errs = [];
  p.on('pageerror', (e) => errs.push(e.message));
  p.on('dialog', (d) => d.accept());

  let failed = 0;
  let passed = 0;
  const t = async (name, fn) => {
    let r;
    try { r = await fn(); } catch (e) { r = e.message; }
    if (r === true) { passed += 1; console.log('OK  ', name); } else { failed += 1; console.log('FAIL', name, r); }
  };
  const same = (actual, expected) => JSON.stringify(actual) === JSON.stringify(expected) || JSON.stringify(actual);
  const $text = (sel) => p.$eval(sel, (n) => n.textContent.replace(/\s+/g, ' ').trim());
  const shot = async (name) => { if (SHOTS) await p.screenshot({ path: path.join(SHOTS, name), fullPage: true }); };
  const open = async (search = '') => {
    await p.goto(`http://localhost${PAGE}${search}`, { waitUntil: 'networkidle0' });
    await p.waitForSelector('.vf-review-progress');
    await p.evaluate(() => document.querySelectorAll('.sf-toolbar, [id^="sfToolbar"], [id^="sfwdt"]').forEach((n) => n.remove()));
  };
  /** Запрос к API от имени страницы. */
  const api = (method, url, body) => p.evaluate(async (m, u, b) => {
    const { csrfToken } = JSON.parse(document.querySelector('[data-island="cash-operations-pages"]').dataset.props);
    const r = await fetch(u, { method: m, headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-Token': csrfToken }, body: b === undefined ? undefined : JSON.stringify(b) });
    const text = await r.text();
    if (!r.ok) throw new Error(`${m} ${u}: ${r.status} ${text.slice(0, 300)}`);
    return text === '' ? null : JSON.parse(text);
  }, method, url, body);
  const row = (id) => `#tx-${id}`;
  const decided = (id) => p.waitForSelector(`${row(id)}.vf-review-row--decided`);
  const press = (scope, text) => p.evaluate((s, label) => {
    const button = [...document.querySelectorAll(`${s} button`)].find((n) => n.textContent.replace(/\s+/g, ' ').trim().startsWith(label));
    if (!button) throw new Error(`нет кнопки «${label}» в ${s}`);
    button.click();
  }, scope, text);
  const pick = async (scope, name) => {
    await p.click(`${scope} .vf-reference-cell > button`);
    await p.waitForSelector(`.vf-reference-window input`);
    await p.type(`.vf-reference-window input`, name);
    await p.keyboard.press('Enter');
  };
  const progress = async () => (await $text('.vf-review-progress')).match(/\d+/g).map(Number);
  /** Ответы на решения: 'fail' — 500, число — задержка, мс. */
  let verdicts = [];
  let closes = [];
  let onVerdict = null;
  let onClose = null;
  /** Подмена состояния, которого на стенде нет: ИИ подключён; месяц закрыт другим человеком. */
  let aiReady = false;
  let closedElsewhere = false;
  let openMonth = '';
  const REVIEW = { month: '', months: [], items: [], total: 0, page: 1, limit: 50, counts: { queue: { total: 0, pending: 0 }, sample: { total: 0, pending: 0 } }, groups: [], materiality: { threshold: null, source: 'top', auto_threshold: null, top_size: 10 }, ai_check: { refusal: null, checked: 0, disagreed: 0 }, totals: [], accuracy: [], accuracy_days: 100, history: [] };
  const reply = (r, status, body) => r.respond({ status, contentType: 'application/json', body: JSON.stringify(body) });
  await p.setRequestInterception(true);
  p.on('request', (r) => {
    const url = r.url();
    if (closedElsewhere && url.includes(API)) {
      if (r.method() === 'GET' || closedElsewhere === 'accepted') reply(r, 200, { ...REVIEW, month: openMonth, months: [{ key: openMonth, label: 'месяц' }], closed: true });
      else reply(r, 422, { error: { code: 'domain_rule_violated', message: 'Месяц уже закрыт.' } });
    } else if (aiReady && r.method() === 'GET' && url.includes(API)) reply(r, 200, { ...REVIEW, month: openMonth, months: [{ key: openMonth, label: 'месяц' }], closed: false });
    else if (url.endsWith(`${API}/verdicts`)) {
      const body = JSON.parse(r.postData());
      verdicts.push(body);
      const plan = onVerdict === null ? null : onVerdict(body);
      if (plan === 'fail') r.respond({ status: 500, contentType: 'application/json', body: '{}' });
      else if (typeof plan === 'number') setTimeout(() => r.continue(), plan);
      else r.continue();
    } else if (url.endsWith(`${API}/close`)) {
      closes.push(JSON.parse(r.postData()));
      r.respond(onClose());
    } else r.continue();
  });

  await p.goto('http://localhost/login');
  await p.type('input[name="_username"]', 'owner@app.ru');
  await p.type('input[name="_password"]', 'password');
  await Promise.all([p.waitForNavigation(), p.click('button[type=submit]')]);

  await open();
  const { month, materiality } = await api('GET', API);
  openMonth = month;
  const threshold = materiality.source === 'manual' ? materiality.threshold : null;
  const options = await api('GET', '/api/cash/transactions/form');
  const categories = await p.$eval('[data-island="cash-operations-pages"]', (n) => JSON.parse(n.dataset.props).categories);
  const parents = new Set(categories.map((c) => c.parentId));
  const leaves = categories.filter((c) => !parents.has(c.id) && c.flow !== 'in' && categories.filter((o) => o.name.includes(c.name)).length === 1);
  const [first, second] = leaves;
  const account = options.accounts.find((a) => a.currency === 'RUB');
  const [alpha, beta] = COUNTERPARTIES.split(',').map((id) => ({ id }));
  const created = [];
  const others = new Map();
  // Версия решения — из ответа на него же: чужое решение, принятое позже, уборка не отменит.
  p.on('response', async (r) => {
    if (r.url().endsWith(`${API}/verdicts`) && r.ok()) {
      for (const item of (await r.json()).items) if (!created.includes(item.id)) others.set(item.id, item.undo_version);
    }
  });
  /** Убирает следы сценария и после сбоя: порог, свои операции, свои решения по чужим (по версии своего решения). */
  const cleanUp = async () => {
    onVerdict = null;
    aiReady = false;
    closedElsewhere = false;
    await api('PUT', `${API}/materiality`, { threshold });
    for (const [id, version] of others) await api('POST', `${API}/undo`, { month, id, version });
    others.clear();
    const { deleted } = await api('POST', '/api/cash/transactions/bulk-delete', { ids: created });
    return deleted === created.length || deleted;
  };
  const create = async (n, patch) => {
    const { id } = await api('POST', '/api/cash/transactions', {
      occurred_at: `${month}-15`, money_account_id: account.id, direction: 'OUTFLOW', amount: `${100 + n}.00`, cashflow_category_id: null, project_direction_id: null,
      responsibility_center_id: null, counterparty_id: null, description: `${NOTE} ${n}`, idempotency_key: uuid7(), ...patch,
    });
    created.push(id);
    return id;
  };
  const groupIds = [];
  const plain = [];
  let withArticle = '';
  try {
    for (let n = 1; n <= 3; n += 1) groupIds.push(await create(n, { counterparty_id: alpha.id }));
    for (let n = 4; n <= 7; n += 1) plain.push(await create(n, {}));
    withArticle = await create(8, { counterparty_id: beta.id, cashflow_category_id: first.id });
  } catch (e) {
    await cleanUp();
    throw e;
  }

  await open();
  await shot('r01-list.png');
  await t('строки, группа, вкладка и заголовок', async () => same([
    await $text('.vf-ops-head h1'), await p.$$eval('.vf-review-group', (n) => n.length > 0), (await $text('.vf-review-groups__row')).includes('Операций: 3'),
    await p.$$eval('a.active[href="/finance/cash-transactions/review"]', (n) => n.length > 0),
  ], ['Проверка статей ДДС', true, true, true]));

  await t('статья одной операции записывается сразу, фокус — на следующей, адрес прежний', async () => {
    const [done, total] = await progress();
    const url = p.url();
    await pick(row(plain[0]), first.name);
    await decided(plain[0]);
    const focus = await p.evaluate((id) => {
      const active = document.activeElement?.closest('.vf-review-row');
      const rows = [...document.querySelectorAll('.vf-review-row')];
      return active !== null && active !== undefined && rows.indexOf(active) > rows.findIndex((r) => r.id === `tx-${id}`);
    }, plain[0]);
    return same([await progress(), p.url() === url, (await $text(row(plain[0]))).includes(`Исправлено${first.name}`), focus], [[done + 1, total], true, true, true]);
  });

  await t('двойное нажатие уходит один раз', async () => {
    verdicts = [];
    onVerdict = () => 300;
    await p.evaluate((s) => { const b = [...document.querySelectorAll(`${s} button`)].find((n) => n.textContent.trim() === 'Верно'); b.click(); b.click(); }, row(withArticle)).catch(() => {});
    await decided(withArticle);
    onVerdict = null;
    return same([verdicts.length, verdicts[0].category_id], [1, null]);
  });

  await t('«Отменить» возвращает прежнюю статью', async () => {
    const [done, total] = await progress();
    await press(row(plain[0]), 'Отменить');
    await p.waitForSelector(`${row(plain[0])}:not(.vf-review-row--decided)`);
    return same([await progress(), (await $text(row(plain[0]))).includes('Без статьи')], [[done - 1, total], true]);
  });

  await t('сбой одного решения не теряет остальные', async () => {
    onVerdict = ({ operations }) => (operations[0].id === plain[1] ? 'fail' : 200);
    for (const id of plain.slice(0, 3)) await pick(row(id), first.name);
    await decided(plain[2]);
    await decided(plain[0]);
    onVerdict = null;
    const alert = await $text(`${row(plain[1])} [role="alert"]`);
    await shot('r02-fail.png');
    return same([alert.includes('Не удалось сохранить'), await p.$$eval(`${row(plain[1])}.vf-review-row--decided`, (n) => n.length)], [true, 0]);
  });

  await t('отказ сервера: текст у строки, строка перечитана', async () => {
    const tx = plain[3];
    await api('POST', '/api/cash/transactions/assign', { field: 'category', items: [{ id: tx, value: second.id, expected: null }] });
    await pick(row(tx), first.name);
    await p.waitForSelector(`${row(tx)} [role="alert"]`);
    return same([(await $text(`${row(tx)} [role="alert"]`)).includes('Операция изменилась'), (await $text(`${row(tx)} .vf-review-decision__current`)).includes(second.name)], [true, true]);
  });

  await t('группа: выбор статьи ждёт кнопку «Заменить у 3», решаются все', async () => {
    verdicts = [];
    const row0 = '.vf-review-groups__row';
    await pick(row0, second.name);
    const before = verdicts.length;
    await shot('r03-group.png');
    await press(row0, 'Заменить у 3');
    for (const id of groupIds) await decided(id);
    return same([before, verdicts.length, verdicts[0].operations.length], [0, 1, 3]);
  });

  await t('порог: ошибка в поле, сохранение, снова от оборота', async () => {
    const link = '.vf-review-bar .vf-review-bar__link';
    await p.click(link);
    await p.type('.vf-review-bar .vf-num', '-5');
    await p.keyboard.press('Enter');
    await p.waitForSelector('.vf-review-bar .invalid-feedback');
    await p.$eval('.vf-review-bar .vf-num', (n) => n.select());
    await p.type('.vf-review-bar .vf-num', '150 000,50');
    await p.keyboard.press('Enter');
    await p.waitForFunction(() => document.querySelector('.vf-review-threshold').textContent.includes('(вручную)'));
    const text = await $text('.vf-review-threshold');
    await api('PUT', `${API}/materiality`, { threshold });
    return text.replace(/\s/g, '').includes('150000,50') || text;
  });

  await t('режим «Все» и месяц живут в адресе, «Назад» возвращает', async () => {
    await open();
    await p.evaluate(() => [...document.querySelectorAll('.vf-review-show a')].find((n) => n.textContent === 'Все').click());
    await p.waitForSelector(`${row(plain[0])}.vf-review-row--decided`);
    const url = new URL(p.url());
    await p.goBack();
    await p.waitForFunction((s) => document.querySelector(s) === null, {}, row(plain[0]));
    return same([url.searchParams.get('show'), url.searchParams.get('month')], ['all', month]);
  });

  await p.setViewport({ width: 390, height: 844 });
  await open('?show=all');
  await shot('r04-mobile.png');
  await t('390 px: страница не шире экрана', () => p.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth || String(document.documentElement.scrollWidth)));
  await p.setViewport({ width: 1440, height: 1000 });

  await t('решена вся страница — список перечитан, месяц можно закрыть', async () => {
    await open();
    for (let i = 0; i < 5; i += 1) {
      const rows = (await api('GET', API)).items;
      if (rows.length === 0) break;
      for (const r of rows) {
        if (r.category === null) await pick(row(r.id), first.name);
        else await press(row(r.id), 'Верно');
      }
      await p.waitForFunction((id) => document.getElementById(`tx-${id}`) === null, {}, rows[rows.length - 1].id);
    }
    await p.waitForSelector('.vf-review-empty');
    await shot('r05-done.png');
    return same([(await $text('.vf-review-empty')).includes('Всё решено'), await p.$eval('.vf-review-close', (n) => n.disabled)], [true, false]);
  });

  await t('закрытие: повтор после сбоя идёт с тем же ключом', async () => {
    onClose = () => ({ status: 500, contentType: 'application/json', body: '{}' });
    await p.click('.vf-review-close');
    await p.waitForSelector('.alert-danger');
    await p.waitForFunction(() => document.querySelector('.vf-review-close:not([disabled])') !== null && document.querySelector('[inert]') === null);
    onClose = () => ({ status: 200, contentType: 'application/json', body: '{"checked":8,"corrected":7}' });
    await p.click('.vf-review-close');
    await p.waitForSelector('.alert-success');
    return same([(await $text('.alert-success')).includes('проверено 8, исправлено 7'), closes.length, closes[0].review_id === closes[1].review_id], [true, 2, true]);
  });

  await t('ответ не уводит фокус из группы, где уже выбирают статью', async () => {
    const id = await create(9, { cashflow_category_id: first.id });
    for (let n = 10; n <= 11; n += 1) await create(n, { counterparty_id: alpha.id });
    await open();
    onVerdict = () => 500;
    await press(row(id), 'Верно');
    await p.click('.vf-review-groups__row .vf-reference-cell > button');
    await p.waitForSelector('.vf-reference-window input');
    await decided(id);
    onVerdict = null;
    return p.evaluate(() => document.activeElement.matches('.vf-reference-window input') || document.activeElement.outerHTML.slice(0, 200));
  });

  await t('ИИ-перепроверка: пустой успешный ответ — «Запрос принят»', async () => {
    aiReady = true;
    await open();
    // Ответ 204 подменяется в странице: перехваченный запрос с пустым ответом Chrome не завершает.
    await p.evaluate(() => {
      const send = window.fetch;
      window.fetch = (url, init) => (String(url).endsWith('/ai-check') ? Promise.resolve(new Response(null, { status: 204 })) : send(url, init));
    });
    await press('.vf-review-ai', 'Перепроверить с ИИ');
    await p.waitForSelector('.alert');
    aiReady = false;
    return (await $text('.alert')).includes('Запрос принят') || (await $text('.alert'));
  });

  await t('месяц закрыли сразу после решения: принятый ответ тоже перечитывает список', async () => {
    await open('?show=all');
    closedElsewhere = 'accepted';
    await press('.vf-review-row--decided', 'Отменить');
    await p.waitForSelector('.vf-review-empty');
    closedElsewhere = false;
    return (await $text('.vf-review-empty')).includes('проверен') || (await $text('.vf-review-empty'));
  });

  await t('месяц закрыли в другом окне: после отказа список перечитан', async () => {
    await open('?show=all');
    closedElsewhere = true;
    await press('.vf-review-row:not(.vf-review-row--decided)', 'В');
    if (await p.$('.vf-reference-window input')) await p.keyboard.type(first.name).then(() => p.keyboard.press('Enter'));
    await p.waitForSelector('.vf-review-empty');
    closedElsewhere = false;
    return (await $text('.vf-review-empty')).includes('проверен') || (await $text('.vf-review-empty'));
  });

  await t('уборка: порог и чужие решения возвращены, операции удалены', cleanUp);
  await t('ошибок на странице нет', async () => errs.length === 0 || errs.join('; '));

  await browser.close();
  console.log(`${passed} passed, ${failed} failed`);
  process.exit(failed ? 1 : 0);
})();
