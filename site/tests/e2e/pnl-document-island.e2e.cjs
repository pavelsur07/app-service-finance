// Браузерный сценарий страниц «Документ ОПиУ» (создание, правка, копия, просмотр) на поднятом стенде (не входит в phpunit).
// Нужны: собранный фронт (npm run build), приложение по адресу SITE_IP (Host: localhost), пользователь
// owner@app.ru/password с правом записи, DOC_ID — документ ОПиУ с основанием ДДС (рубли, не возврат).
// Запуск (Chrome в контейнере, сеть стенда):
//   docker run --rm --network <сеть> -e NODE_PATH=/usr/src/app/node_modules -e SITE_IP=<ip> -e DOC_ID=<uuid> \
//     -v $PWD:/site -v <папка>:/shots -w /site --entrypoint node zenika/alpine-chrome:with-puppeteer \
//     tests/e2e/pnl-document-island.e2e.cjs /shots
// Сценарий создаёт документ, правит и удаляет его — гонять на стенде, не на проде.
const path = require('path');
const puppeteer = require('puppeteer');

const { SITE_IP, DOC_ID } = process.env;
const SHOTS = process.argv[2] || '';
const NUMBER = `E2E-${Date.now()}`;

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
  const leaveBy = (text) => Promise.all([p.waitForNavigation({ waitUntil: 'networkidle0' }), press(text)]);
  const retype = async (sel, value) => {
    // Не клик: поле у нижнего края закрывает прилипшая панель действий.
    await p.$eval(sel, (n) => { n.focus(); n.select(); });
    await p.keyboard.press('Backspace');
    if (value !== '') await p.type(sel, value);
  };
  const row = (index, field) => p.$$eval('.vf-docform-op', (rows, i, f) => rows[i].querySelector(`[id$="-${f}"]`).id, index, field).then((id) => `#${id}`);
  const pickLeaf = async (button) => {
    await p.click(button);
    const leaf = await p.waitForSelector('[role="treeitem"]:not([aria-expanded]):not([aria-disabled="true"]):not(.dds-tree__all)');
    await leaf.click();
    await p.waitForFunction(() => document.querySelector('[role="treeitem"]') === null);
  };
  const count = (sel) => p.$$eval(sel, (n) => n.length);

  await p.goto('http://localhost/login');
  await p.type('input[name="_username"]', 'owner@app.ru');
  await p.type('input[name="_password"]', 'password');
  await Promise.all([p.waitForNavigation(), p.click('button[type=submit]')]);

  // Создание.
  await open('/documents/new', '.vf-docform');
  await shot('d01-new-1440.png');
  await t('new: footer, help, one row, remove disabled', async () => same(`${(await $text('.vf-docform-footer__state')).startsWith('Документ ещё не создан')}|${await count('.vf-docform-help')}|${await count('.vf-docform-op')}|${await p.$eval('.vf-docform-op [aria-label^="Удалить"]', (n) => n.disabled)}`, 'true|1|1|true'));
  await press('Создать документ');
  await p.waitForSelector('.vf-docform-summary');
  await t('empty amount: summary and focus', async () => same(`${(await $text('.vf-docform-summary')).includes('Операция 1, сумма: Введите сумму')}|${(await p.evaluate(() => document.activeElement.id)).endsWith('-amount')}`, 'true|true'));
  await p.keyboard.press('Tab');
  await t('leaving the empty field keeps the error', async () => same(await count('.vf-docform-op [aria-invalid="true"]'), 1));
  await shot('d02-new-error-1440.png');
  await p.type('#doc-number', NUMBER);
  await retype(await row(0, 'amount'), '1250,5');
  await pickLeaf(await row(0, 'categoryId'));
  await t('corrected field is not an error', async () => same(await count('.vf-docform-op [aria-invalid]'), 0));
  await t('amount formatted', async () => same((await $value(await row(0, 'amount'))).replace(/\s/g, ' '), '1 250,50'));
  await t('nature follows the category', async () => ['Доход', 'Расход'].includes(await $text('.vf-docform-op .vf-docform-flow')) || $text('.vf-docform-op .vf-docform-flow'));
  await p.click(await row(0, 'categoryId'));
  await (await p.waitForSelector('.dds-tree__all')).click();
  await t('category can be cleared', async () => same(await $text('.vf-docform-op .vf-docform-flow'), '—'));
  await pickLeaf(await row(0, 'categoryId'));
  await press('Добавить операцию');
  await t('focus on the new row category', async () => same(await p.evaluate(() => document.activeElement.id), (await row(1, 'categoryId')).slice(1)));
  await retype(await row(1, 'amount'), '100');
  await t('row without category is out of totals', async () => (await $text('.vf-docform-ops__totals')).includes('1 без статьи — не входят в итог') || $text('.vf-docform-ops__totals'));
  await p.click('#doc-projectDirectionId');
  await p.waitForSelector('.vf-ops-pop__list button:not([aria-current])');
  await p.click('.vf-ops-pop__list button:not([aria-current])');
  await t('header project goes to rows', async () => (await $text('.vf-docform-inherit-notice')).includes('подставлен в 2 из 2 операций') || $text('.vf-docform-inherit-notice'));
  await shot('d03-new-filled-1440.png');
  await p.click('.breadcrumb a');
  await p.waitForSelector('[role="dialog"]');
  await t('leaving by a link asks', async () => (await $text('[role="dialog"]')).includes('Выйти без сохранения?'));
  await shot('d04-leave-1440.png');
  await press('Остаться');
  await press('Создать документ');
  await p.waitForSelector('.vf-docform-summary');
  await t('server rule is shown, data kept', async () => same(`${(await $text('.vf-docform-summary')).includes('Укажите ЦФО для проекта')}|${await $value('#doc-number')}`, `true|${NUMBER}`));
  // Без проекта подставится системная пара «Общий проект × Общий ЦФО».
  await open('/documents/new', '.vf-docform');
  await p.type('#doc-number', NUMBER);
  await p.type('#doc-description', 'Проверка');
  await retype(await row(0, 'amount'), '1250,5');
  await pickLeaf(await row(0, 'categoryId'));
  await leaveBy('Создать документ');
  await p.waitForFunction((n) => document.body.textContent.includes(n), {}, NUMBER);
  await t('created: journal with a notice', async () => (await p.evaluate(() => document.body.textContent)).includes('Документ ОПиУ создан.'));
  const id = await p.evaluate(async (n) => (await (await fetch(`/api/finance/documents`)).json()).items.find((d) => d.number === n)?.documentId, NUMBER);

  // Правка.
  await open(`/documents/${id}/edit`, '.vf-docform');
  await t('edit: clean, save disabled', async () => same(`${await $text('.vf-docform-footer__state')}|${await p.$eval('.vf-docform-footer button[type=submit]', (n) => n.disabled)}`, 'Все изменения сохранены|true'));
  await p.click('[aria-label="Дублировать операцию 1"]');
  await t('duplicate below, dirty', async () => same(`${await count('.vf-docform-op')}|${await $text('.vf-docform-footer__state')}`, '2|Есть несохранённые изменения'));
  await p.click('[aria-label="Удалить операцию 2"]');
  await t('remove → clean again, focus on add', async () => same(`${await $text('.vf-docform-footer__state')}|${await p.evaluate(() => document.activeElement.textContent.trim())}`, 'Все изменения сохранены|Добавить операцию'));
  await retype(await row(0, 'amount'), '−70,1');
  await leaveBy('Сохранить');
  await open(`/documents/${id}`, '.vf-docform-facts');
  await t('show: saved amount', async () => (await $text('table')).includes('−70,10') || $text('table'));
  await shot('d05-show-1440.png');

  // Одновременная правка.
  await open(`/documents/${id}/edit`, '.vf-docform');
  const other = await browser.newPage();
  await other.goto(`http://localhost/documents/${id}/edit`, { waitUntil: 'networkidle0' });
  await other.type('#doc-description', ' вторая');
  await Promise.all([other.waitForNavigation(), other.$eval('.vf-docform-footer button[type=submit]', (n) => n.click())]);
  await other.close();
  await p.bringToFront();
  await p.type('#doc-number', '-X');
  await press('Сохранить');
  await p.waitForSelector('.vf-docform-summary');
  await t('stale edit is refused', async () => (await $text('.vf-docform-summary')).includes('Документ изменён другим пользователем') || $text('.vf-docform-summary'));
  await shot('d06-conflict-1440.png');
  await press('Открыть заново без моих правок');
  await p.waitForFunction(() => document.querySelector('#doc-description')?.value.includes('вторая'));
  await t('reopened with the saved data', async () => same(await $value('#doc-number'), NUMBER));

  // Копия и удаление.
  await press('Ещё');
  await leaveBy('Дублировать документ');
  await p.waitForSelector('.vf-docform');
  await t('copy: creation form with source values', async () => same(`${await $text('.vf-docform-head h1')}|${await $value('#doc-number')}|${await $value(await row(0, 'amount'))}`, `Копия документа ОПиУ|${NUMBER}|−70,10`));
  await shot('d07-copy-1440.png');
  await open(`/documents/${id}/edit`, '.vf-docform');
  await press('Ещё');
  await shot('d08-menu-1440.png');
  await press('Удалить документ');
  await p.waitForSelector('[role="dialog"]');
  await shot('d09-delete-1440.png');
  await leaveBy('Переместить в удалённые');
  await t('deleted: notice', async () => p.waitForFunction(() => document.body.textContent.includes('Документ ОПиУ перемещён в «Удалённые».'), { timeout: 5000 }).then(() => true));

  // Документ с основанием ДДС.
  await open(`/documents/${DOC_ID}/edit`, '.vf-docform');
  await t('basis: allocated in full', async () => (await $text('.vf-docform-recon__state')).includes('Всё распределено') || $text('.vf-docform-recon__state'));
  const amount = await $value(await row(0, 'amount'));
  await retype(await row(0, 'amount'), '1');
  await press('Добавить операцию на остаток');
  await t('fill the rest', async () => same(`${await count('.vf-docform-op')}|${(await $text('.vf-docform-recon__state')).includes('Всё распределено')}`, '2|true'));
  await retype(await row(0, 'amount'), `9${amount.replace(/\s/g, '')}`);
  await t('over the basis', async () => (await $text('.vf-docform-recon__state')).includes('Сохранить нельзя'));
  await shot('d10-basis-1440.png');

  for (const [name, url] of [['new', '/documents/new'], ['edit', `/documents/${DOC_ID}/edit`], ['show', `/documents/${DOC_ID}`]]) {
    for (const width of [1280, 390]) {
      await p.setViewport({ width, height: 900 });
      await open(url, '.vf-docform-head');
      await t(`${name}: no horizontal scroll at ${width}`, async () => same(await p.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth), true));
      await shot(`d11-${name}-${width}.png`);
    }
  }

  await t('no page errors', async () => errs.length === 0 || errs.join('; '));
  console.log(`\n${passed} passed, ${failed} failed`);
  await browser.close();
  process.exit(failed ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(1); });
