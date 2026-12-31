// Браузерный сценарий раздела «Контрагенты» (список, форма, архив, названия, нормализация) на поднятом стенде (не входит в phpunit).
// Нужны: собранный фронт (npm run build), приложение по адресу SITE_IP (Host: localhost), пользователь owner@app.ru/password с правом записи.
// Запуск — как у cash-import-island.e2e.cjs. Созданных контрагентов E2E-… сценарий оставляет в архиве: удаления в разделе нет.
// Нормализация только открывается: «Применить» изменило бы чужие записи стенда.
const path = require('path');
const puppeteer = require('puppeteer');

const { SITE_IP } = process.env;
const SHOTS = process.argv[2] || '';
const stamp = String(Date.now());
// Буквами: длинное число правила названий принимают за номер счёта и ничего не предлагают.
const NOTE = `E2E-${stamp.slice(-9).replace(/\d/g, (n) => 'АБВГДЕЖЗИК'[n])}`;
const INN = `9${stamp.slice(-9)}`;
const RAW = `ООО "${NOTE}"`;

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
  const text = (sel) => p.$eval(sel, (n) => n.textContent.replace(/\s+/g, ' ').trim());
  const shot = async (name) => {
    await p.evaluate(() => document.querySelectorAll('.sf-toolbar, [id^="sfToolbar"], [id^="sfwdt"]').forEach((n) => n.remove()));
    if (SHOTS) await p.screenshot({ path: path.join(SHOTS, name), fullPage: true });
  };
  const open = async (url, ready) => {
    await p.goto(`http://localhost${url}`, { waitUntil: 'networkidle0' });
    await p.waitForSelector(ready);
    await p.evaluate(() => document.querySelectorAll('.sf-toolbar, [id^="sfToolbar"], [id^="sfwdt"]').forEach((n) => n.remove()));
  };
  const press = async (label, root = 'body') => {
    const handle = await p.evaluateHandle((s, r) => [...document.querySelector(r).querySelectorAll('button, a')].filter((n) => n.textContent.replace(/\s+/g, ' ').trim() === s).pop(), label, root);
    await handle.click();
  };
  const retype = async (sel, value) => {
    await p.$eval(sel, (n) => { n.focus(); n.select(); });
    await p.keyboard.press('Backspace');
    if (value !== '') await p.type(sel, value);
  };
  const until = (fn, ...args) => p.waitForFunction(fn, {}, ...args).then(() => true);
  const notice = (part) => until((s) => [...document.querySelectorAll('.alert[role="status"]')].some((n) => n.textContent.includes(s)), part);
  const noOverflow = async () => (await p.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)) || p.url();
  const save = () => Promise.all([p.waitForNavigation({ waitUntil: 'networkidle0' }), press('Сохранить')]);
  // Меняем только созданную запись: все действия строки — внутри её строки таблицы.
  let own = null;
  const LIST = `/counterparties/?q=${NOTE}`;

  await p.goto('http://localhost/login', { waitUntil: 'networkidle0' });
  await p.type('input[name="_username"], input[name="email"], input[type="email"]', 'owner@app.ru');
  await p.type('input[type="password"]', 'password');
  await Promise.all([p.waitForNavigation({ waitUntil: 'networkidle0' }), p.$eval('input[type="password"]', (n) => n.form.requestSubmit())]);

  await t('форма: пустое наименование и короткий ИНН — у полей, фокус на первом', async () => {
    await open('/counterparties/new', '#counterparty-name');
    await p.type('#counterparty-inn', '123');
    await press('Сохранить');
    await p.waitForSelector('#counterparty-name-error');
    return same(`${await text('#counterparty-inn-error')} ${await p.evaluate(() => document.activeElement.id)}`, 'ИНН — 10 или 12 цифр. counterparty-name');
  });
  await t('создание: после сохранения — список с итогом', async () => {
    await p.type('#counterparty-name', RAW);
    await retype('#counterparty-inn', INN);
    await p.type('#counterparty-kpp', '770101001');
    await save();
    return notice('Контрагент добавлен');
  });
  await t('поиск по Enter: адрес, чип и счётчик', async () => {
    await p.waitForSelector('input[name="q"]');
    await p.type('input[name="q"]', NOTE);
    await p.keyboard.press('Enter');
    await until(() => document.querySelector('.vf-bar')?.textContent.includes('Найдено 1 контрагент'));
    const ids = await p.$$eval('tr[data-id]', (n, name) => n.filter((x) => x.querySelector('a.vf-strong').textContent === name).map((x) => x.dataset.id), RAW);
    if (ids.length !== 1) return `создана не одна запись: ${ids.length}`;
    own = `tr[data-id="${ids[0]}"]`;
    await shot('cp1-list.png');
    return same(`${new URL(p.url()).searchParams.get('q')} ${(await text('.vf-ops-applied')).includes('Поиск')}`, `${NOTE} true`);
  });
  if (own === null) {
    console.log('FAIL созданный контрагент не найден — изменяющие шаги не выполняются');
    await browser.close();
    process.exit(1);
  }
  await t('«Назад» снимает поиск, «Вперёд» возвращает', async () => {
    await p.goBack();
    await until(() => document.querySelector('input[name="q"]').value === '');
    await p.goForward();
    return until((s) => document.querySelector('input[name="q"]').value === s, NOTE);
  });
  await t('занятый ИНН — у поля', async () => {
    await open('/counterparties/new', '#counterparty-name');
    await p.type('#counterparty-name', `${NOTE} второй`);
    await p.type('#counterparty-inn', INN);
    await press('Сохранить');
    await p.waitForSelector('#counterparty-inn-error');
    return (await text('#counterparty-inn-error')).includes('уже существует');
  });
  await t('«Применить» предложенное, затем «Вернуть исходное»', async () => {
    await open(LIST, `${own} .vf-name-suggest`);
    await press('Применить', `${own} .vf-name-suggest`);
    await notice('Название обновлено: ООО «');
    await p.waitForSelector(`${own} .vf-name-origin .vf-link-btn`);
    await shot('cp2-applied.png');
    return true;
  });
  await t('форма объясняет ручное название', async () => {
    await open(LIST, own);
    await Promise.all([p.waitForNavigation({ waitUntil: 'networkidle0' }), p.click(`${own} a.vf-strong`)]);
    await p.waitForSelector('[role="note"]');
    await shot('cp3-form.png');
    return (await text('[role="note"]')).includes(`ООО «${NOTE}» (задано вручную). Изменение наименования его не поменяет. Вернуть исходное можно в списке контрагентов.`) || text('[role="note"]');
  });
  await t('исходное возвращается, предложение появляется снова', async () => {
    await open(LIST, `${own} .vf-name-origin`);
    await press('Вернуть исходное', own);
    await notice('Возвращено исходное название');
    return p.waitForSelector(`${own} .vf-name-suggest`).then(() => true);
  });
  await t('правка: реквизиты сохраняются', async () => {
    await open(LIST, own);
    await Promise.all([p.waitForNavigation({ waitUntil: 'networkidle0' }), p.click(`${own} a.vf-strong`)]);
    await p.waitForSelector('#counterparty-kpp');
    await retype('#counterparty-kpp', '');
    await p.select('#counterparty-type', 'SELF_EMPLOYED');
    await save();
    await notice('Контрагент обновлён');
    await open(LIST, own);
    return same(await p.$$eval(`${own} td`, (n) => n.slice(1, 4).map((x) => x.textContent).join('|')), `${INN}|—|Самозанятый`);
  });
  await t('в архив с подтверждением: строка уходит, пустое состояние предлагает сброс', async () => {
    await open(LIST, own);
    await p.click(`${own} .vf-actions button`);
    await shot('cp4-menu.png');
    await press('В архив', `${own} .dropdown-menu.show`);
    await p.waitForSelector('.modal.show');
    await shot('cp5-confirm.png');
    await press('В архив', '.modal.show');
    await notice('Контрагент отправлен в архив');
    await p.waitForSelector('.vf-empty');
    return same(await text('.vf-empty__title'), 'Ничего не найдено');
  });
  await t('«Показывать архив»: строка и счётчик архивных', async () => {
    await p.click('input[role="switch"]');
    await until(() => document.querySelector('.vf-bar')?.textContent.includes('из них в архиве 1'));
    return same(new URL(p.url()).searchParams.get('show_archived'), '1');
  });
  await t('возврат из архива и снова в архив', async () => {
    await open(`${LIST}&show_archived=1`, own);
    for (const [item, button, result] of [['Вернуть из архива', 'Вернуть', 'возвращён из архива'], ['В архив', 'В архив', 'отправлен в архив']]) {
      await until((row, label) => document.querySelector(row)?.textContent.includes(label) && document.querySelector('.modal.show') === null && document.querySelector('[inert]') === null, own, item === 'В архив' ? 'Активен' : 'В архиве');
      await p.click(`${own} .vf-actions button`);
      await press(item, `${own} .dropdown-menu.show`);
      await p.waitForSelector('.modal.show');
      await press(button, '.modal.show');
      await notice(result);
    }
    return true;
  });
  await t('тип и страница за концом списка', async () => {
    await open('/counterparties/?show_archived=1&limit=1&page=999999', 'tbody tr');
    await until(() => !window.location.search.includes('999999'));
    await press('ИП', '.vf-seg');
    await until(() => window.location.search.includes('type=INDIVIDUAL_ENTREPRENEUR') && !window.location.search.includes('page='));
    return same(await p.$$eval('.vf-seg .active', (n) => n.length), 1);
  });
  await t('нормализация: предпросмотр открывается', async () => {
    await open('/counterparties/display-names/normalize', '.h2');
    await shot('cp6-normalize.png');
    return (await text('.card-body')).includes('Останется как есть');
  });
  await t('телефон: список, форма и нормализация без горизонтальной прокрутки', async () => {
    await p.setViewport({ width: 390, height: 844 });
    const results = [];
    for (const [url, ready, name] of [['/counterparties/?show_archived=1', 'tbody tr', 'cp7-m-list.png'], ['/counterparties/new', '#counterparty-name', 'cp8-m-form.png'], ['/counterparties/display-names/normalize', '.h2', 'cp9-m-normalize.png']]) {
      await open(url, ready);
      await shot(name);
      results.push(await noOverflow());
    }
    return results.every((r) => r === true) || results.join(',');
  });
  await t('ошибок в консоли страницы нет', async () => errs.length === 0 || errs.join('; '));

  await browser.close();
  console.log(`${passed} OK, ${failed} FAIL`);
  process.exit(failed === 0 ? 0 : 1);
})();
