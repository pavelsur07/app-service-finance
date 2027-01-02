// Браузерный сценарий импорта ДДС (файл, колонки, профиль, предпросмотр, результат, 1С, журнал) на поднятом стенде (не входит в phpunit).
// Нужны: собранный фронт (npm run build), воркер async_sync, приложение по адресу SITE_IP (Host: localhost),
// пользователь owner@app.ru/password с правом записи и активный счёт с номером BANK_ACCOUNT.
// Запуск — как у cash-transfer-island.e2e.cjs, плюс -e BANK_ACCOUNT=<номер счёта> и -e PART=file|rest: части
// независимы, их можно гонять параллельно; без PART идут обе.
// Сценарий создаёт операции с описанием E2E-… и не удаляет их — гонять на стенде, не на проде.
const fs = require('fs');
const os = require('os');
const path = require('path');
const puppeteer = require('puppeteer');

const { SITE_IP, PART = '', BANK_ACCOUNT = '40702810726140001479' } = process.env;
const SHOTS = process.argv[2] || '';
const NOTE = `E2E-${PART}${Date.now()}`;

let page = null;
(async () => {
  const browser = await puppeteer.launch({
    executablePath: '/usr/bin/chromium-browser',
    ignoreDefaultArgs: ['--hide-scrollbars'],
    args: ['--no-sandbox', '--disable-dev-shm-usage', `--host-resolver-rules=MAP localhost ${SITE_IP}`],
  });
  const p = await browser.newPage();
  page = p;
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

  const fits = () => p.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth);
  const body = async () => (await $text('main, body')).replace(/\u00a0/g, ' ');
  const has = async (...parts) => { const text = await body(); return parts.filter((s) => !text.includes(s)).join(' | ') || true; };
  const waitText = (s) => p.waitForFunction((x) => document.body.textContent.replace(/\u00a0/g, ' ').includes(x), {}, s);
  const file = (name, text) => { const f = path.join(os.tmpdir(), name); fs.writeFileSync(f, text); return f; };
  const { options, chooseAccount } = require('./reference-picker.cjs');
  const accountField = '.vf-reference-field > button';
  const upload = async (url, f, account) => {
    await open(url, 'input[type=file]');
    if (account) await chooseAccount(p, accountField, account);
    await (await p.$('input[type=file]')).uploadFile(f);
    await press('Далее');
  };
  // Суммы и номера свои у каждого прогона: иначе сверка найдёт операции прошлого.
  const run = Date.now() % 1000000;
  const whole = 1000 + run;
  const ru = (n) => String(n).replace(/\B(?=(\d{3})+$)/g, ' ');
  const day = (n) => `0${n}.12.2026`;
  const HEAD = 'Дата;Сумма;Назначение;Номер';
  const first = file('e2e-1.csv', `${HEAD}\n${day(1)};${whole},50;${NOTE} один;${run}1\n${day(2)};-${whole};${NOTE} два;${run}2\n`);
  // Те же операции: у первой новое описание, третья строка — с ошибкой даты.
  const second = file('e2e-2.csv', `${HEAD}\n${day(1)};${whole},50;${NOTE} один новое;${run}1\n${day(2)};-${whole};${NOTE} два;${run}2\nне дата;5;${NOTE} три;3\n`);

  // Файл → колонки.
  await open('/cash/import/file', 'input[type=file]');
  await p.click(accountField);
  await p.waitForSelector(options);
  const account = await p.$$eval(options, (nodes) => (nodes.find((o) => o.textContent.includes('Альфа')) ?? nodes[0]).value);
  await p.keyboard.press('Escape');
  await t('file: template link', async () => same(await p.$$eval('a[download]', (n) => n.map((a) => a.getAttribute('href')).join()), '/cash/import/file/template'));
  await shot('i01-file-1440.png');
  if (PART !== 'rest') {
  await upload('/cash/import/file', file('bad.pdf', 'x'), account);
  await p.waitForSelector('.alert-danger');
  await t('file: wrong type is refused in place', async () => (await $text('.alert-danger')).length > 5);
  await upload('/cash/import/file', first, account);
  await p.waitForSelector('select[name="date"]');
  await clean();
  await t('mapping: file rows are shown', () => has(`${NOTE} один`, 'Первые строки файла'));
  await p.select('select[name="date"]', '');
  await p.select('select[name="amount"]', '');
  await press('Далее');
  await t('mapping: missing columns are named', () => has('Укажите колонку с датой', 'Укажите колонку суммы, прихода или расхода'));
  for (const [name, column] of [['date', 'Дата'], ['amount', 'Сумма'], ['description', 'Назначение'], ['doc_number', 'Номер']]) await p.select(`select[name="${name}"]`, column);
  await p.type('input[maxlength="255"]', NOTE);
  await press('Сохранить');
  await waitText(`Профиль «${NOTE}» сохранён.`);
  await t('mapping: profile is saved, columns stay', async () => same(await $value('select[name="description"]'), 'Назначение'));
  await shot('i02-mapping-1440.png');

  // Предпросмотр → результат.
  await leaveBy('Далее');
  await p.waitForSelector('[data-testid="import-summary"]');
  await clean();
  await t('preview: two new operations', () => has('Создать операций: 2', `+${ru(whole)},50`, 'Новая операция'));
  await shot('i03-preview-1440.png');
  await leaveBy('Запустить импорт');
  await waitText('Состояние: Завершён');
  await clean();
  await t('result: finishes by itself with two operations', () => has('Создано операций2', 'Разнести операции'));
  await shot('i04-result-1440.png');
  await p.goto('http://localhost/cash/import/file/preview', { waitUntil: 'networkidle0' });
  await t('preview after start leads to the result', async () => p.url().includes('/cash/import/file/result/') || p.url());

  // Повтор с новым описанием: профиль, выбор, отбор.
  await upload('/cash/import/file', second, account);
  await p.waitForSelector('select[name="date"]');
  await clean();
  await p.select('select[name="description"]', '');
  const profile = await p.$$eval('select option', (n, note) => n.find((o) => o.textContent === note).value, NOTE);
  await p.evaluate((id) => { [...document.querySelectorAll('select')].find((s) => [...s.options].some((o) => o.value === id)).dataset.e2e = 'profile'; }, profile);
  await p.select('[data-e2e="profile"]', profile);
  await t('mapping: profile fills the form', async () => same(await $value('select[name="description"]'), 'Назначение'));
  await leaveBy('Далее');
  await p.waitForSelector('[data-testid="import-summary"]');
  await clean();
  await t('preview: one update, one error, nothing selected', () => has('Создать операций: 0', 'Обновить описаний: 0', 'Ошибок: 1'));
  await p.click('input[type=checkbox][aria-label^="Обновить описание"]');
  await waitText('Обновить описаний: 1');
  await p.select('select', 'invalid');
  await p.waitForFunction(() => document.querySelectorAll('input[aria-label^="Обновить описание"]').length === 0);
  await p.goBack();
  await p.waitForSelector('input[aria-label^="Обновить описание"]');
  await t('preview: selection survives the filter and Back', async () => same(await p.$eval('input[aria-label^="Обновить описание"]', (n) => n.checked), true));
  await p.reload({ waitUntil: 'networkidle0' });
  await p.waitForSelector('input[aria-label^="Обновить описание"]');
  await clean();
  await t('preview: selection survives reload', async () => same(await p.$eval('input[aria-label^="Обновить описание"]', (n) => n.checked), true));
  await press('Снять выбор');
  await waitText('Обновить описаний: 0');
  await press('Выбрать все обновления (1)');
  await waitText('Обновить описаний: 1');
  await shot('i05-preview-update-1440.png');

  // В другой вкладке загрузили другой файл — этот предпросмотр не запускается.
  const other = await browser.newPage();
  await other.goto('http://localhost/cash/import/file', { waitUntil: 'networkidle0' });
  await other.waitForSelector('input[type=file]');
  await chooseAccount(other, accountField, account);
  await (await other.$('input[type=file]')).uploadFile(file('e2e-3.csv', `${HEAD}\n${day(3)};7;${NOTE} чужой;9\n`));
  await Promise.all([other.waitForNavigation({ waitUntil: 'networkidle0' }), other.$eval('form.card button[type=submit]', (n) => n.click())]);
  await other.close();
  await p.bringToFront();
  await press('Запустить импорт');
  await p.waitForSelector('.alert-warning');
  await t('preview: another file in session is refused', async () => /Открыть заново|Выбрать колонки/.test(await $text('.alert-warning')) || $text('.alert-warning'));
  await shot('i06-changed-1440.png');

  await upload('/cash/import/file', second, account);
  await p.waitForSelector('select[name="date"]');
  await clean();
  for (const [name, column] of [['date', 'Дата'], ['amount', 'Сумма'], ['description', 'Назначение'], ['doc_number', 'Номер']]) await p.select(`select[name="${name}"]`, column);
  await leaveBy('Далее');
  await p.waitForSelector('input[aria-label^="Обновить описание"]');
  await p.click('input[aria-label^="Обновить описание"]');
  await leaveBy('Запустить импорт');
  await waitText('Состояние: Завершён');
  await t('result: only the description is updated', () => has('Создано операций0', 'Обновлено описаний1', 'Строк с ошибками1'));
  await open('/import-logs?source=cash%3Afile&date_from=2026-12-01', 'tbody tr');
  await t('logs: filter from the address works', async () => same(await p.$$eval('tbody tr', (n) => n.every((r) => r.textContent.includes('Файл xlsx/csv'))), true));
  await shot('i09-logs-1440.png');
  await press('Сбросить');
  await p.waitForFunction(() => window.location.search === '');
  }

  if (PART !== 'file') {
  // Выписка 1С.
  const doc = (n, from, to, sum) => ['СекцияДокумент=Платежное поручение', `Номер=${run}${n}`, `Дата=0${n}.12.2026`, `Сумма=${sum}`, `ПлательщикСчет=${from}`, 'Плательщик=ООО Плательщик', 'ПлательщикИНН=7700000001', `ПлательщикРасчСчет=${from}`, `ПолучательСчет=${to}`, 'Получатель=ООО Получатель', 'ПолучательИНН=7700000002', `ПолучательРасчСчет=${to}`, from === BANK_ACCOUNT ? `ДатаСписано=0${n}.12.2026` : `ДатаПоступило=0${n}.12.2026`, `НазначениеПлатежа=${NOTE} выписка ${n}`, 'КонецДокумента'].join('\r\n');
  const ALIEN = '40702810000000000001';
  const statement = file('e2e.txt', ['1CClientBankExchange', 'ВерсияФормата=1.03', 'Кодировка=Windows', 'ДатаНачала=01.12.2026', 'ДатаКонца=31.12.2026', `РасчСчет=${BANK_ACCOUNT}`, 'СекцияРасчСчет', 'ДатаНачала=01.12.2026', 'ДатаКонца=31.12.2026', `РасчСчет=${BANK_ACCOUNT}`, 'НачальныйОстаток=0.00', 'КонецРасчСчет', doc(4, BANK_ACCOUNT, ALIEN, `${whole}.11`), doc(5, ALIEN, BANK_ACCOUNT, `${whole}.22`), 'КонецФайла', ''].join('\r\n'));
  await upload('/cash/import/bank1c', first);
  await p.waitForSelector('.alert-danger');
  await t('1c: a wrong file is refused in place', async () => (await $text('.alert-danger')).length > 5);
  await upload('/cash/import/bank1c', statement);
  await waitText('Перезаписывать дубли');
  await clean();
  await t('1c: preview shows both sides', () => has('операций: 2', `+${ru(whole)},22`, 'ООО Получатель', 'ООО Плательщик'));
  await shot('i07-1c-preview-1440.png');
  await press('Импортировать');
  await waitText('Выписка 1С импортирована');
  await t('1c: totals', () => has('Создано операций2', 'Найдено дублей0', 'Ошибок0', '04.12.2026 – 05.12.2026'));
  await shot('i08-1c-done-1440.png');
  await open('/cash/import/bank1c/preview', '.alert-warning');
  await t('1c: preview without a file leads to upload', async () => (await $text('.alert-warning')).includes('Загрузить файл') || $text('.alert-warning'));

  // Профили.
  const PROFILE = `${NOTE} профиль`;
  await open('/cash/import/file/profiles/new', 'input[name="date"]');
  await press('Сохранить');
  await t('profile: name is required', () => has('Укажите название профиля.'));
  await p.type('input[maxlength="255"]', PROFILE);
  await p.type('input[name="date"]', 'Дата');
  await leaveBy('Сохранить');
  await waitText(`Профиль «${PROFILE}» сохранён.`);
  await clean();
  await p.evaluate((note) => [...document.querySelectorAll('tbody a')].find((a) => a.textContent === note).click(), PROFILE);
  await p.waitForSelector('input[name="date"]');
  await clean();
  await t('profile: columns are read back', async () => same(await $value('input[name="date"]'), 'Дата'));
  await retype('input[name="currency"]', 'Валюта');
  await leaveBy('Сохранить');
  await waitText(`Профиль «${PROFILE}» сохранён.`);
  await clean();
  await shot('i10-profiles-1440.png');
  await p.click(`button[aria-label="Удалить профиль ${PROFILE}"]`);
  await waitText('Удалить профиль?');
  await p.evaluate(() => document.querySelector('.modal .btn-danger, [role="dialog"] .btn-danger, [role="alertdialog"] .btn-danger').click());
  await waitText('Профиль удалён.');
  await t('profile: deleted', async () => { await p.waitForFunction((l) => !document.querySelector(`button[aria-label="${l}"]`), {}, `Удалить профиль ${PROFILE}`); return true; });

  // Телефон.
  await upload('/cash/import/file', second, account);
  await p.waitForSelector('select[name="date"]');
  for (const [name, column] of [['date', 'Дата'], ['amount', 'Сумма'], ['description', 'Назначение']]) await p.select(`select[name="${name}"]`, column);
  await p.setViewport({ width: 390, height: 844 });
  await t('390px: mapping has no horizontal scroll', fits);
  await leaveBy('Далее');
  await p.waitForSelector('[data-testid="import-summary"]');
  for (const [name, url, ready] of [['preview', '/cash/import/file/preview', '[data-testid="import-summary"]'], ['mapping', '/cash/import/file/mapping', 'select[name="date"]'], ['file', '/cash/import/file', 'input[type=file]'], ['1c', '/cash/import/bank1c', 'input[type=file]'], ['logs', '/import-logs', 'tbody tr'], ['profile', '/cash/import/file/profiles/new', 'input[name="date"]']]) {
    await open(url, ready);
    await t(`390px: ${name} has no horizontal scroll`, fits);
    await shot(`i11-${name}-390.png`);
  }
  }
  await t('no page errors', async () => errs.length === 0 || errs.join('; '));

  await browser.close();
  console.log(`${passed} passed, ${failed} failed`);
  process.exit(failed ? 1 : 0);
})().catch(async (e) => {
  // Где остановились: адрес и сообщения страницы.
  if (page) console.error('STUCK', page.url(), await page.$$eval('.alert, .invalid-feedback, h1', (n) => n.map((x) => x.textContent.trim()).join(' | ')).catch(() => ''));
  console.error(e);
  process.exit(1);
});
