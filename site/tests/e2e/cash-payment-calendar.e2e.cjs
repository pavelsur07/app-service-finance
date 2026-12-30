// Браузерный сценарий платёжного календаря на поднятом стенде (не входит в phpunit).
// Нужны: собранный фронт (npm run build), приложение по адресу SITE_IP (Host: localhost), пользователь
// owner@app.ru/password с правом записи, рублёвый счёт и статьи ДДС.
// Запуск (Chrome в контейнере, сеть стенда):
//   docker run --rm --network <сеть> -e NODE_PATH=/usr/src/app/node_modules -e SITE_IP=<ip> \
//     -v $PWD:/site -v <папка>:/shots -w /site --entrypoint node zenika/alpine-chrome:with-puppeteer \
//     tests/e2e/cash-payment-calendar.e2e.cjs /shots
// Сценарий создаёт платежи с пометкой E2E и отменяет их — гонять на стенде, не на проде.
const crypto = require('crypto');
const path = require('path');
const puppeteer = require('puppeteer');

const { SITE_IP } = process.env;
const SHOTS = process.argv[2] || '';
const NOTE = `E2E-${Date.now()}`;
const uuid7 = () => { const time = Date.now().toString(16).padStart(12, '0'); return `${time.slice(0, 8)}-${time.slice(8)}-7${crypto.randomUUID().slice(15)}`; };
const PAGE = '/finance/payment-calendar';
const API = '/api/cash/payment-calendar';

(async () => {
  const browser = await puppeteer.launch({
    executablePath: '/usr/bin/chromium-browser',
    args: ['--no-sandbox', '--disable-dev-shm-usage', `--host-resolver-rules=MAP localhost ${SITE_IP}`],
  });
  const p = await browser.newPage();
  await p.setViewport({ width: 1440, height: 1000 });
  p.setDefaultTimeout(10000);
  const errs = [];
  p.on('pageerror', (e) => errs.push(e.message));

  let failed = 0;
  let passed = 0;
  const t = async (name, fn) => {
    let r;
    try { r = await fn(); } catch (e) { r = e.message; }
    if (r === true) { passed += 1; console.log('OK  ', name); } else { failed += 1; console.log('FAIL', name, r); }
  };
  const same = (actual, expected) => JSON.stringify(actual) === JSON.stringify(expected) || JSON.stringify(actual);
  const shot = async (name) => { if (SHOTS) await p.screenshot({ path: path.join(SHOTS, name), fullPage: true }); };
  const open = async (search = '') => {
    await p.goto(`http://localhost${PAGE}${search}`, { waitUntil: 'networkidle0' });
    await p.waitForSelector('.vf-cal-bar0, .vf-cal-empty');
    await p.evaluate(() => document.querySelectorAll('.sf-toolbar, [id^="sfToolbar"], [id^="sfwdt"]').forEach((n) => n.remove()));
  };
  const props = () => p.$eval('[data-island="cash-calendar"]', (n) => JSON.parse(n.dataset.props));
  /** Запрос к API от имени страницы. */
  const api = (method, url, body) => p.evaluate(async (m, u, b) => {
    const { csrfToken } = JSON.parse(document.querySelector('[data-island="cash-calendar"]').dataset.props);
    const r = await fetch(u, { method: m, headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-Token': csrfToken }, body: b === undefined ? undefined : JSON.stringify(b) });
    const text = await r.text();
    if (!r.ok) throw new Error(`${m} ${u}: ${r.status} ${text.slice(0, 300)}`);
    return text === '' ? null : JSON.parse(text);
  }, method, url, body);
  const click = (scope, text) => p.evaluate((s, label) => {
    const button = [...document.querySelectorAll(`${s} button`)].find((n) => n.textContent.replace(/\s+/g, ' ').trim().startsWith(label));
    if (!button) throw new Error(`нет кнопки «${label}» в ${s}`);
    button.click();
  }, scope, text);
  /** Подписи видимых платежей сценария (сетка или список по дням). */
  const chips = () => p.$$eval('.vf-cal-chip, .vf-cal-days .vf-cal-li', (all, note) => all.filter((n) => n.offsetParent && (n.title + n.textContent).includes(note)).length, NOTE);
  const receipt = (text) => p.waitForFunction((s) => document.querySelector('.alert-success')?.textContent.includes(s), {}, text);
  const wide = () => p.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth);
  const created = [];

  try {
    await p.goto('http://localhost/login', { waitUntil: 'networkidle0' });
    await p.type('input[type=email], input[name=_username], input[name=email]', 'owner@app.ru');
    await p.type('input[type=password]', 'password');
    await Promise.all([p.waitForNavigation({ waitUntil: 'networkidle0' }), p.click('form button[type=submit]')]);
    await open();
    const { today, categories } = await props();
    const day = (n) => new Date(new Date(`${today}T00:00:00Z`).getTime() + n * 86400000).toISOString().slice(0, 10);
    const leafs = (nodes) => nodes.flatMap((n) => (n.children?.length ? leafs(n.children) : [n]));
    const category = leafs(categories).find((c) => c.flow === 'out');
    const add = async (n, amount, name) => {
      const key = uuid7();
      created.push(key);
      await api('POST', `${API}/change`, { action: 'create', key, category: category.id, type: 'OUTFLOW', amount, date: day(n), currency: 'RUB', comment: `${NOTE} ${name}` });
      return key;
    };
    await add(1, '11.00', 'Аренда');
    await add(2, '12.00', 'Связь');
    const plan = async (id) => (await api('GET', `${API}?from=${day(-2)}&to=${day(11)}`)).plans.find((x) => x.id === id);

    await t('кнопки «Списком» нет, платежи сценария на ленте', async () => {
      await open();
      const list = await p.$$eval('.vf-cal a', (all) => all.filter((n) => n.textContent.includes('Списком')).length);
      return same([list, await chips()], [0, 2]);
    });
    await t('поиск по комментарию оставляет один платёж, прогноз не меняется', async () => {
      const kpi = () => p.$eval('.vf-cal-kpi', (n) => n.textContent);
      const before = await kpi();
      await click('.vf-cal-filt', 'Фильтры');
      await p.type('[aria-label="Поиск операций"]', `${NOTE} аренда`);
      await shot('calendar-filters-1440.png');
      await p.keyboard.press('Enter');
      await p.waitForFunction(() => location.search.includes('text='));
      return same([await chips(), (await kpi()) === before], [1, true]);
    });
    await t('фильтр переживает перезагрузку страницы', async () => {
      await p.reload({ waitUntil: 'networkidle0' });
      return same(await chips(), 1);
    });
    await t('«Согласовать» меняет статус', async () => {
      await p.click(`.vf-cal-chip[title*="${NOTE}"]`);
      await p.waitForSelector('.vf-cal-panel');
      await shot('calendar-detail-1440.png');
      await click('.vf-cal-foot', 'Согласовать');
      await receipt('Согласовано');
      return same((await plan(created[0])).status, 'APPROVED');
    });
    await t('отбор по статусу «Согласовано» находит его', async () => {
      await open(`?status=APPROVED&text=${NOTE}`);
      return same(await chips(), 1);
    });
    await t('у согласованного платежа кнопки «Согласовать» нет', async () => {
      await p.click(`.vf-cal-chip[title*="${NOTE}"]`);
      await p.waitForSelector('.vf-cal-foot');
      const text = await p.$eval('.vf-cal-foot', (n) => n.textContent);
      await p.keyboard.press('Escape');
      return text.includes('Согласовать') ? text : true;
    });
    await t('согласование отменяется', async () => {
      const { version } = await plan(created[1]);
      await open(`?text=${NOTE}%20Связь`);
      await p.click(`.vf-cal-chip[title*="${NOTE}"]`);
      await p.waitForSelector('.vf-cal-foot');
      await click('.vf-cal-foot', 'Согласовать');
      await receipt('Согласовано');
      await click('.alert-success', 'Отменить');
      await receipt('Действие отменено');
      const after = await plan(created[1]);
      return same([after.status, after.version > version], ['PLANNED', true]);
    });
    await t('удалённый платёж уходит в «Вне прогноза»', async () => {
      await open(`?text=${NOTE}%20Связь`);
      await p.click(`.vf-cal-chip[title*="${NOTE}"]`);
      await p.waitForSelector('.vf-cal-foot');
      await click('.vf-cal-foot', 'Удалить');
      await receipt('Операция отменена');
      await p.waitForSelector('.vf-cal-outside');
      await p.click('.vf-cal-outside');
      // Панель показывает свежие данные, когда лента перечитается.
      await p.waitForFunction((note) => document.querySelector('.vf-cal-panel')?.textContent.includes(note), {}, `${NOTE} Связь`);
      await shot('calendar-outside-1440.png');
      const row = await p.$$eval('.vf-cal-panel li', (all, note) => all.find((n) => n.textContent.includes(note))?.textContent ?? '', `${NOTE} Связь`);
      return (row.includes('Отменено') && !row.includes('Перевод')) || row;
    });
    await t('без совпадений лента говорит об этом', async () => {
      await open('?text=нет-такого-платежа');
      return p.$eval('.vf-cal-none', (n) => n.textContent.includes('нет платежей с такими фильтрами'));
    });
    await t('закладка прежнего списка открывает ленту с её датой', async () => {
      await open(`?view=list&from=${day(1)}&to=${day(20)}`);
      return same(await p.$eval('[data-from]', (n) => n.dataset.from), day(1));
    });
    await p.setViewport({ width: 390, height: 844, isMobile: true, hasTouch: true });
    await t('390 px: страница, фильтры и панели без горизонтальной прокрутки', async () => {
      await open();
      const page = await wide();
      await click('.vf-cal-filt', 'Фильтры');
      const filters = await wide();
      await shot('calendar-filters-390.png');
      await open(`?text=${NOTE}`);
      await p.click('.vf-cal-days .vf-cal-li');
      await p.waitForSelector('.vf-cal-foot');
      await shot('calendar-detail-390.png');
      const detail = await wide();
      await open();
      await p.click('.vf-cal-outside');
      await p.waitForSelector('.vf-cal-panel .vf-cal-list');
      await shot('calendar-outside-390.png');
      return same([page, filters, detail, await wide()], [true, true, true, true]);
    });
    await t('нет ошибок страницы', async () => same(errs, []));
  } catch (e) {
    failed += 1;
    console.log('FAIL', e.message);
  } finally {
    try {
      const today = (await props()).today;
      const at = (n) => new Date(new Date(`${today}T00:00:00Z`).getTime() + n * 86400000).toISOString().slice(0, 10);
      const live = (await api('GET', `${API}?from=${at(-2)}&to=${at(11)}`)).plans.filter((x) => created.includes(x.id));
      if (live.length) await api('POST', `${API}/change`, { action: 'cancel', ids: live.map((x) => x.id), versions: Object.fromEntries(live.map((x) => [x.id, x.version])) });
    } catch (e) { failed += 1; console.log('FAIL уборка', e.message); }
    await browser.close();
  }
  console.log(`${passed} OK, ${failed} FAIL`);
  process.exit(failed ? 1 : 0);
})();
