// Браузерный сценарий страницы «Новая операция ДДС» на поднятом стенде (не входит в phpunit).
// Нужны: приложение по адресу SITE_IP (Host: localhost), пользователь owner@app.ru/password
// с ролью владельца, у компании есть счёт и статья притока. Запуск — как у dds-operation-page.e2e.cjs
// (без TX_ID). Сценарий создаёт операцию — гонять на стенде, не на проде.
const path = require('path');
const puppeteer = require('puppeteer');

const { SITE_IP } = process.env;
const SHOTS = process.argv[2] || '';
const NEW = '/finance/cash-transactions/new';
const STAMP = `e2e новая операция ${Date.now()}`;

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

  await open(`${NEW}?direction=OUTFLOW`, '#dds-op-amount');
  await shot('new-01-default-1440.png');
  await t('title and heading', async () => same(`${(await p.title()).trim()}|${await $text('h1.dds-op__title')}`, 'Новая операция ДДС|Новая операция ДДС'));
  await t('status', async () => same(await $text('.dds-op__status'), 'Операция ещё не сохранена'));
  await t('direction defaults to Приток', async () => same(await $text('.dds-seg__input:checked + .dds-seg__text'), 'Приток'));

  // Пустая сумма → проверка до отправки, страница не уходит.
  await press('Сохранить');
  await t('summary: amount required', async () => same(await $text('.dds-op__summary li'), 'Сумма: Укажите сумму'));
  await t('focus on amount', async () => same(await p.evaluate(() => document.activeElement.id), 'dds-op-amount'));
  await shot('new-02-validation-1440.png');

  // Уход с правками → окно.
  await p.type('#dds-op-amount', '1');
  await press('Отмена');
  await t('leave dialog with changes', async () => (await dialog()).includes('Выйти без сохранения?') || 'no dialog');
  await shot('new-03-leave-1440.png');
  await press('Остаться');

  // Обрыв связи: страница остаётся, повтор с тем же ключом сохраняет одну операцию.
  await p.click('.dds-seg__opt--out');
  await retype('#dds-op-amount', '2 750,4');
  await p.type('#dds-op-description', STAMP);
  await t('amount formatted on blur', async () => same(await $value('#dds-op-amount'), '2750,40'));
  await p.setOfflineMode(true);
  await press('Сохранить');
  await p.waitForSelector('.dds-op__summary');
  await t('offline: retry is safe', async () => (await $text('.dds-op__summary')).includes('Повторите, не меняя данные') || await $text('.dds-op__summary'));
  await p.setOfflineMode(false);
  await leaveBy('Сохранить');
  await t('saved → list with its filters', async () => p.url().endsWith('/finance/cash-transactions/?direction=OUTFLOW') || p.url());
  await t('notice in list', async () => (await p.waitForFunction(() => document.body.textContent.includes('Операция добавлена.'), { timeout: 5000 })) && true);
  await t('one operation in list', async () => {
    const found = await p.evaluate(async (s) => (await (await fetch(`/api/cash/transactions?q=${encodeURIComponent(s)}`)).json()), STAMP);

    return (found.items ?? []).filter((item) => JSON.stringify(item).includes(STAMP)).length === 1 || JSON.stringify(found).slice(0, 300);
  });
  await shot('new-04-list-1440.png');

  await open(NEW, '#dds-op-amount');
  for (const width of [1280, 390]) {
    await noScroll(width);
    await shot(`new-01-default-${width}.png`);
  }

  await t('no page errors', async () => errs.length === 0 || errs.join('; '));
  console.log(`\n${passed} passed, ${failed} failed`);
  await browser.close();
  process.exit(failed ? 1 : 0);
})();
