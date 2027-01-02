// Браузерный сценарий переводов между счетами (создание, правка, просмотр, удалённые) на поднятом стенде (не входит в phpunit).
// Нужны: собранный фронт (npm run build), приложение по адресу SITE_IP (Host: localhost), пользователь
// owner@app.ru/password с правом записи, два активных рублёвых счёта и один в USD или EUR.
// Запуск (Chrome в контейнере, сеть стенда):
//   docker run --rm --network <сеть> -e NODE_PATH=/usr/src/app/node_modules -e SITE_IP=<ip> \
//     -v $PWD:/site -v <папка>:/shots -w /site --entrypoint node zenika/alpine-chrome:with-puppeteer \
//     tests/e2e/cash-transfer-island.e2e.cjs /shots
// Сценарий создаёт перевод и удаляет его — гонять на стенде, не на проде.
const path = require('path');
const puppeteer = require('puppeteer');

const { SITE_IP } = process.env;
const SHOTS = process.argv[2] || '';
const NOTE = `E2E-${Date.now()}`;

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
  const same = (actual, expected) => actual === expected || String(actual);
  const $text = (sel) => p.$eval(sel, (n) => n.textContent.replace(/\s+/g, ' ').trim());
  const $value = (sel) => p.$eval(sel, (n) => n.value);
  const shot = async (name) => { if (SHOTS) await p.screenshot({ path: path.join(SHOTS, name), fullPage: true }); };
  const clean = () => p.evaluate(() => document.querySelectorAll('.sf-toolbar, [id^="sfToolbar"], [id^="sfwdt"]').forEach((n) => n.remove()));
  const open = async (url, ready) => {
    await p.goto(`http://localhost${url}`, { waitUntil: 'networkidle0' });
    await p.waitForSelector(ready);
    await clean();
  };
  const press = async (text) => {
    const handle = await p.evaluateHandle((s) => [...document.querySelectorAll('button, a.btn, a.dropdown-item')].filter((n) => n.textContent.replace(/\s+/g, ' ').trim() === s).pop(), text);
    await handle.click();
  };
  const leaveBy = (text) => Promise.all([p.waitForNavigation({ waitUntil: 'networkidle0' }), press(text)]).catch(async (e) => {
    await shot('t99-stuck.png');
    throw new Error(`${text}: ${e.message}; ${await p.$$eval('[role="alert"]', (n) => n.map((x) => x.textContent).join(' '))}`);
  });
  const retype = async (sel, value) => {
    // Не клик: поле у нижнего края закрывает прилипшая панель действий.
    await p.$eval(sel, (n) => { n.focus(); n.select(); });
    await p.keyboard.press('Backspace');
    if (value !== '') await p.type(sel, value);
  };
  const count = (sel) => p.$$eval(sel, (n) => n.length);

  await p.goto('http://localhost/login');
  await p.type('input[name="_username"]', 'owner@app.ru');
  await p.type('input[name="_password"]', 'password');
  await Promise.all([p.waitForNavigation(), p.click('button[type=submit]')]);

  const F = (name) => `#cash-transfer-${name}`;
  const fits = () => p.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth);
  const { options, chooseAccount } = require('./reference-picker.cjs');
  const accounts = async () => {
    await p.click(F('sourceAccount'));
    await p.waitForSelector(options);
    const list = await p.$$eval(options, (nodes) => nodes.map((o) => ({ id: o.value, currency: o.querySelector('small').textContent.trim() })));
    await p.keyboard.press('Escape');
    return list;
  };

  // Создание.
  await open('/finance/cash-transfers/new', F('sourceAccount'));
  const list = await accounts();
  const rub = list.filter((a) => a.currency === 'RUB');
  const foreign = list.find((a) => a.currency === 'USD' || a.currency === 'EUR');
  await t('stand has two RUB accounts and one USD/EUR', async () => (rub.length >= 2 && foreign !== undefined) || JSON.stringify(list.map((a) => a.currency)));
  await press('Создать перевод');
  await p.waitForSelector('.dds-op__summary');
  await t('new: four required fields are explained, focus on the first', async () => same(`${await count('.dds-op__summary li')}|${await p.evaluate(() => document.activeElement.id)}`, '4|cash-transfer-sourceAccount'));
  await shot('t01-errors-1440.png');
  await chooseAccount(p, F('sourceAccount'), rub[0].id);
  await chooseAccount(p, F('targetAccount'), rub[1].id);
  await retype(F('sourceAmount'), '1500,5');
  await t('same currency: target repeats source and is read-only', async () => same(`${await $value(F('targetAmount'))}|${await p.$eval(F('targetAmount'), (n) => n.readOnly)}`, '1500,5|true'));
  await chooseAccount(p, F('targetAccount'), foreign.id);
  await t('other currency: target is entered by hand', async () => same(await p.$eval(F('targetAmount'), (n) => n.readOnly), false));
  await retype(F('targetAmount'), '15');
  await retype(F('description'), NOTE);
  await t('amount is formatted after leaving the field', async () => same(`${(await $value(F('sourceAmount'))).replace(/\s/g, ' ')}|${await $value(F('targetAmount'))}`, '1500,50|15,00'));
  await shot('t02-filled-1440.png');
  await leaveBy('Создать перевод');
  await p.waitForSelector('.dds-info');
  await clean();
  const url = new URL(p.url()).pathname;
  await t('created: transfer page with notice, sums and rate', async () => {
    const text = (await $text('.dds-op')).replace(/\u00a0/g, ' ');
    return ['Перевод создан.', '1 500,50', '15,00', 'Эффективный курс', '1 RUB = 0,00999', NOTE].filter((s) => !text.includes(s)).join() || true;
  });
  await shot('t03-show-1440.png');

  // Правка.
  await leaveBy('Редактировать');
  await p.waitForSelector(F('sourceAmount'));
  await clean();
  await t('edit: save is disabled until something changes', async () => same(await p.$eval('.dds-op__save', (n) => n.disabled), true));
  await retype(F('sourceAmount'), '1600');
  await press('Отмена');
  await p.waitForFunction(() => document.body.textContent.includes('Выйти без сохранения?'));
  await press('Остаться');
  await t('edit: leaving asks first, staying keeps the value', async () => same((await $value(F('sourceAmount'))).replace(/\s/g, ' '), '1600,00'));
  // Чужая правка в другой вкладке — отказ с перечитыванием.
  const other = await browser.newPage();
  await other.goto(`http://localhost${url}/edit`, { waitUntil: 'networkidle0' });
  await other.waitForSelector(F('description'));
  await other.type(F('description'), ' x');
  await Promise.all([other.waitForNavigation({ waitUntil: 'networkidle0' }), other.$eval('.dds-op__save', (n) => n.click())]);
  await other.close();
  await p.bringToFront();
  await press('Сохранить перевод');
  await p.waitForSelector('.dds-op__summary');
  await t('edit: stale version is refused with reload', async () => (await $text('.dds-op__summary')).includes('Открыть заново') || $text('.dds-op__summary'));
  await shot('t04-conflict-1440.png');
  await press('Открыть заново');
  await p.waitForFunction((id) => document.querySelector(id)?.value.includes('x'), {}, F('description'));
  await retype(F('sourceAmount'), '1600');
  await leaveBy('Сохранить перевод');
  await p.waitForSelector('.dds-info');
  await t('edit: saved', async () => (await $text('.dds-op')).replace(/\u00a0/g, ' ').includes('1 600,00') || $text('.dds-op'));

  // Телефон.
  await p.setViewport({ width: 390, height: 844 });
  for (const [name, address, ready] of [['show', url, '.dds-info'], ['edit', `${url}/edit`, F('sourceAmount')], ['new', '/finance/cash-transfers/new', F('sourceAmount')], ['deleted', '/finance/cash-transfers/deleted', '.vf-ops-page, .card']]) {
    await open(address, ready);
    await t(`390px: ${name} has no horizontal scroll`, fits);
    await shot(`t05-${name}-390.png`);
  }
  await p.setViewport({ width: 1440, height: 1000 });

  // Удаление и восстановление.
  await open(url, '.dds-info');
  await press('Удалить перевод');
  await p.waitForFunction(() => document.body.textContent.includes('Удалить перевод?'));
  await leaveBy('Удалить');
  await p.waitForSelector(`a[href="${url}"]`);
  await clean();
  await t('deleted: list with notice', async () => (await $text('body')).includes('Перевод и обе связанные операции удалены.') || 'нет уведомления');
  await shot('t06-deleted-1440.png');
  await open(url, '.dds-op__banner--warn');
  await press('Восстановить перевод');
  await p.waitForFunction(() => document.querySelector('.dds-op__banner--warn') === null && document.body.textContent.includes('Перевод восстановлен'));
  await t('restored: actions are back', async () => (await $text('.dds-op__head')).includes('Редактировать') || $text('.dds-op__head'));

  // Убираем за собой.
  await press('Удалить перевод');
  await p.waitForFunction(() => document.body.textContent.includes('Удалить перевод?'));
  await leaveBy('Удалить');
  await t('no page errors', async () => errs.length === 0 || errs.join('; '));

  await browser.close();
  console.log(`${passed} passed, ${failed} failed`);
  process.exit(failed ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(1); });
