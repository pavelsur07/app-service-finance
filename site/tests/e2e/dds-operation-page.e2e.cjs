// Браузерный сценарий страниц «Операция ДДС» (правка, просмотр, разбивка) на поднятом стенде (не входит в phpunit).
// Нужны: приложение по адресу SITE_IP (Host: localhost), пользователь owner@app.ru/password
// с ролью владельца, операция-отток TX_ID с одной статьёй-оттоком, без документов ОПиУ и возвратов.
// Запуск (Chrome в контейнере, сеть стенда):
//   docker run --rm --network <сеть> -e NODE_PATH=/usr/src/app/node_modules -e SITE_IP=<ip> -e TX_ID=<uuid> \
//     -v $PWD:/site -v <папка>:/shots -w /site --entrypoint node zenika/alpine-chrome:with-puppeteer \
//     tests/e2e/dds-operation-page.e2e.cjs /shots
// Сценарий меняет операцию (сумма, разбивка, удаление и восстановление) — гонять на стенде, не на проде.
const path = require('path');
const puppeteer = require('puppeteer');

const { SITE_IP, TX_ID } = process.env;
const SHOTS = process.argv[2] || '';
const SHOW = `/finance/cash-transactions/${TX_ID}`;
const EDIT = `${SHOW}/edit`;

(async () => {
  const browser = await puppeteer.launch({
    executablePath: '/usr/bin/chromium-browser',
    ignoreDefaultArgs: ['--hide-scrollbars'],
    args: ['--no-sandbox', '--disable-dev-shm-usage', `--host-resolver-rules=MAP localhost ${SITE_IP}`],
  });
  const p = await browser.newPage();
  await p.setViewport({ width: 1440, height: 1000 });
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
  const $text = (sel) => p.$eval(sel, (n) => n.textContent.trim());
  const $value = (sel) => p.$eval(sel, (n) => n.value);
  const shot = async (name) => {
    if (SHOTS) await p.screenshot({ path: path.join(SHOTS, name), fullPage: true });
  };
  const open = async (url, ready) => {
    await p.goto(`http://localhost${url}`, { waitUntil: 'networkidle0' });
    await p.waitForSelector(ready);
    // Дебаг-панель Symfony (dev-стенд) перекрывает панель действий внизу.
    await p.evaluate(() => document.querySelectorAll('.sf-toolbar, [id^="sfToolbar"], [id^="sfwdt"]').forEach((n) => n.remove()));
  };
  const button = (text) => p.evaluateHandle((s) => [...document.querySelectorAll('button, a.btn')].filter((n) => n.textContent.trim() === s).pop(), text);
  const press = async (text) => { await (await button(text)).click(); };
  const leaveBy = (text) => Promise.all([p.waitForNavigation({ waitUntil: 'networkidle0' }), press(text)]);
  const retype = async (sel, value) => {
    await p.click(sel, { clickCount: 3 });
    await p.keyboard.press('Backspace');
    if (value !== '') await p.type(sel, value);
  };
  const dialog = () => p.waitForSelector('[role="dialog"]').then(() => $text('[role="dialog"]'));
  const noScroll = async (width) => {
    await p.setViewport({ width, height: 900 });
    await t(`no horizontal scroll at ${width}`, async () => same(await p.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth), true));
  };

  await p.goto('http://localhost/login');
  await p.type('input[name="_username"]', 'owner@app.ru');
  await p.type('input[name="_password"]', 'password');
  await Promise.all([p.waitForNavigation(), p.click('button[type=submit]')]);

  // Правка.
  await open(EDIT, '#dds-op-amount');
  await shot('01-edit-1440.png');
  const amount = await $value('#dds-op-amount');
  await t('save disabled, all saved', async () => same(`${await p.$eval('.dds-op__save', (n) => n.disabled)}|${await $text('.dds-op__status')}`, 'true|Все изменения сохранены'));
  await p.type('#dds-op-description', '!');
  await t('dirty: status, save enabled, refunds locked', async () => same(`${await p.$eval('.dds-op__save', (n) => n.disabled)}|${await $text('.dds-op__status')}|${(await $text('#refunds')).includes('Сохраните изменения операции')}`, 'false|Есть несохранённые изменения|true'));
  await p.keyboard.press('Backspace');
  await t('revert → clean', async () => same(await p.$eval('.dds-op__save', (n) => n.disabled), true));

  await p.click('#dds-op-cashflowCategory');
  await shot('02-edit-category-1440.png');
  await p.keyboard.press('Escape');
  await p.click('.dds-seg__opt--in');
  await t('direction resets category with a note', async () => p.evaluate(() => /не подходит для притока и сброшена/.test(document.querySelector('.dds-op__main').textContent)));
  await p.click('.dds-seg__opt--out');

  for (const [value, text] of [['', 'Укажите сумму'], ['abc', 'Введите число, например 1 250,00'], ['0', 'Сумма должна быть больше нуля']]) {
    await retype('#dds-op-amount', value);
    await press('Сохранить');
    await t(`amount "${value}" → ${text}`, async () => same(await $text('#dds-op-amount-error'), text));
  }
  await shot('03-edit-errors-1440.png');
  await press('Отмена');
  await dialog();
  await leaveBy('Выйти без сохранения');
  await t('leave → list', async () => p.url().endsWith('/finance/cash-transactions/') || p.url());

  await open(EDIT, '#dds-op-amount');
  await retype('#dds-op-amount', '5300,5');
  await leaveBy('Сохранить');
  await open(EDIT, '#dds-op-amount');
  await t('saved 5300,50', async () => same(await $value('#dds-op-amount'), '5300,50'));

  // Просмотр → разбивка на две строки.
  await open(SHOW, '.dds-op__title');
  await shot('04-show-1440.png');
  await leaveBy('Разбить по статьям');
  await p.waitForSelector('table input');
  await retype('table input', '5000');
  await press('Добавить строку');
  await press('Остаток — в последнюю строку');
  await t('rest goes to the last row', async () => same(await p.$$eval('table input', (n) => n.map((i) => i.value).join('|')), '5000,00|300,50'));
  await press('Сохранить разбивку');
  await p.waitForSelector('.invalid-feedback, [role="alert"]');
  await t('row without category is refused', async () => (await p.$('table')) !== null);
  await shot('05-splits-error-1440.png');
  await p.click('tbody tr:last-child .vf-ops-pill');
  const leaf = await p.waitForSelector('[role="treeitem"]:not([aria-expanded]):not([aria-selected="true"])');
  await leaf.click();
  await leaveBy('Сохранить разбивку');
  await p.waitForSelector('.dds-op__title');
  await t('splits saved, notice on card', async () => p.evaluate(() => document.body.textContent.includes('Разбивка сохранена.') && document.body.textContent.includes('Изменить разбивку')));
  await shot('06-show-split-1440.png');
  await open(EDIT, '#dds-op-amount');
  await t('amount and category locked for several rows', async () => same(await p.$$eval('#dds-op-amount, #dds-op-cashflowCategory', (n) => n.map((i) => i.disabled).join()), 'true,true'));

  // Обратно в одну строку.
  await open(`${SHOW}/splits`, 'table input');
  await p.click('tbody tr:last-child .text-danger');
  await press('Остаток — в последнюю строку');
  await leaveBy('Сохранить разбивку');

  // Удаление и восстановление.
  await open(SHOW, '.dds-op__title');
  await press('Удалить');
  await dialog();
  await shot('07-show-delete-1440.png');
  await leaveBy('Удалить');
  await open(EDIT, '#dds-op-amount');
  await t('deleted: read-only', async () => same(await p.$eval('.dds-op__fieldset', (n) => n.disabled), true));
  await shot('08-edit-deleted-1440.png');
  await press('Восстановить');
  await p.waitForFunction(() => document.querySelector('.dds-op__fieldset')?.disabled === false, { timeout: 5000 });
  await t('restored: editable again', async () => (await p.$('.dds-op__banner--warn')) === null || 'banner');
  await retype('#dds-op-amount', amount);
  await leaveBy('Сохранить');

  for (const [name, url] of [['edit', EDIT], ['show', SHOW], ['splits', `${SHOW}/splits`]]) {
    for (const width of [1280, 390]) {
      await p.setViewport({ width, height: 900 });
      await open(url, '.dds-op__title');
      await noScroll(width);
      await shot(`09-${name}-${width}.png`);
    }
  }

  await t('no page errors', async () => errs.length === 0 || errs.join('; '));
  console.log(`\n${passed} passed, ${failed} failed`);
  await browser.close();
  process.exit(failed ? 1 : 0);
})();
