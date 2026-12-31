// Браузерный сценарий раздела «Категории ОПиУ» (форма, формула, влияние, помощник, удаление, импорт, сопоставление) на поднятом стенде (не входит в phpunit).
// Нужны: собранный фронт (npm run build), приложение по адресу SITE_IP (Host: localhost), пользователь owner@app.ru/password с правом записи.
// Запуск — как у cash-import-island.e2e.cjs. Созданные статьи E2E-… сценарий удаляет сам.
const fs = require('fs');
const os = require('os');
const path = require('path');
const puppeteer = require('puppeteer');

const { SITE_IP } = process.env;
const SHOTS = process.argv[2] || '';
const NOTE = `E2E-${Date.now()}`;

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
  const field = (name) => `#pl-category-${name}`;
  const rowId = (name) => p.evaluate(async (s) => (await (await fetch('/api/finance/pl-categories')).json()).items.find((i) => i.name === s)?.id ?? null, name);
  const status = (sel) => p.waitForFunction((x) => { const n = document.querySelector(x); return n && n.textContent && !/^(Проверяем|Сверяем|Готовим)/.test(n.textContent.trim()) ? n.textContent.trim() : false; }, {}, sel).then((h) => h.jsonValue());
  const code = `E2E_${NOTE.slice(4)}`;

  // Новая корневая группа.
  await open('/pl-categories/new', field('name'));
  await press('Сохранить');
  await t('new: empty name is refused at the field', async () => same(await $text(`${field('name')}-error`), 'Введите наименование.'));
  await t('new: leaf has no formula, expense type is locked', async () => same([await p.$eval(field('formula'), (n) => n.disabled), await p.$eval(field('expenseType'), (n) => n.disabled)].join(), 'true,true'));
  await p.type(field('name'), NOTE);
  await p.type(field('code'), 'VAT_RATE');
  await p.select(field('type'), 'SUBTOTAL');
  await press('Сохранить');
  await p.waitForSelector(`${field('code')}-error`);
  await t('new: server error lands at the code field, input stays', async () => same(await $value(field('name')), NOTE));
  await shot('p01-new-1440.png');
  await retype(field('code'), code);
  await leaveBy('Сохранить');
  await p.waitForSelector('[data-category]');
  await t('new: list shows the result', () => has('Статья добавлена.', NOTE));
  const root = await rowId(NOTE);

  // Вложенная: родитель из адреса.
  await open(`/pl-categories/new?parent=${root}`, field('name'));
  await t('child: parent is preselected', async () => same(await $value(field('parent')), root));
  await p.type(field('name'), `${NOTE} показатель`);
  await p.select(field('type'), 'KPI');
  await press('Системные');
  await p.click('[data-code="VAT_RATE"]');
  await p.waitForFunction((sel) => document.querySelector(sel).value === 'VAT_RATE', {}, field('formula'));
  await p.$eval(field('formula'), (n) => { n.focus(); n.setSelectionRange(0, 0); });
  await p.click('[data-code="TAX_RATE"]');
  await p.waitForFunction((sel) => document.querySelector(sel).value === 'TAX_RATEVAT_RATE', {}, field('formula'));
  await press('+');
  await t('formula: codes and operators land at the cursor', async () => {
    await p.waitForFunction((sel) => document.querySelector(sel).value.includes('+'), {}, field('formula'));
    return same(await $value(field('formula')), 'TAX_RATE + VAT_RATE');
  });
  await press('Проверить формулу');
  await t('formula: valid tree is confirmed', async () => { const s = await status('[data-formula-check]'); return s.includes('Изменения не сохранены') || s; });
  await retype(field('formula'), 'E2E_NO_SUCH_CODE * (2');
  await t('formula: edit clears the old verdict', async () => same(await $text('[data-formula-check]'), ''));
  await press('Проверить формулу');
  await t('formula: broken one is explained', async () => { const s = await status('[data-formula-check]'); return s.includes(NOTE) || s.includes('Новая') || s; });
  await retype(field('formula'), '2 * 2');
  await press('Проверить влияние');
  await t('impact: report compares before and after', async () => { const s = await status('[data-impact-message]'); return (s.includes('Поля —') && s.includes('Прямые зависимости')) || s; });
  await shot('p02-child-1440.png');
  await retype(field('calcOrder'), '7');
  await t('impact: disappears once the form changes', async () => same(await $text('[data-impact-message]'), ''));
  await press('Проверить влияние');
  await status('[data-impact-message]');
  await leaveBy('Сохранить');
  await p.waitForSelector('[data-category]');
  await t('impact: unchanged report does not stop saving', () => has('Статья добавлена.', `${NOTE} показатель`));
  const child = await rowId(`${NOTE} показатель`);

  // Правка.
  await open(`/pl-categories/${child}/edit`, field('name'));
  await t('edit: saved values are shown', async () => same([await $value(field('formula')), await $value(field('calcOrder')), await $value(field('weightInParent')), await $value(field('parent'))].join('|'), `2 * 2|7|1|${root}`));
  await retype(field('calcOrder'), '5e');
  await press('Сохранить');
  await t('edit: unfinished number is refused, not dropped', async () => same(await $text(`${field('calcOrder')}-error`), 'Введите целое число.'));
  await retype(field('calcOrder'), '7');
  await retype(field('weightInParent'), '0,5');
  await t('edit: comma in weight becomes a point', async () => same(await $value(field('weightInParent')), '0.5'));
  // Устаревшее влияние останавливает сохранение: ответ подменяем, отчёт стенда не меняется.
  await press('Проверить влияние');
  await status('[data-impact-message]');
  await p.evaluate(() => {
    const real = window.fetch;
    window.fetch = async (...args) => {
      const response = await real(...args);
      if (!String(args[0].url ?? args[0]).includes('/assistant/impact')) return response;
      window.fetch = real;
      return new Response(JSON.stringify({ ...(await response.json()), revision: 'changed' }), { status: 200, headers: { 'Content-Type': 'application/json' } });
    };
  });
  await press('Сохранить');
  await waitText('Данные изменились.');
  await t('impact: changed report stops saving', () => has('Статья не сохранена: проверьте расчёт влияния на ОПиУ.'));

  // Помощник: ответы подменяем — ИИ на стенде может быть выключен.
  await open(`/pl-categories/${child}/edit`, field('name'));
  await p.evaluate(() => {
    const real = window.fetch;
    const advice = { state: 'ready', paths: {}, partial: true, similar: [], reason: 'Потому что', question: '', fields: { flow: 'EXPENSE', format: 'PERCENT', type: 'BAD' } };
    window.fetch = (...args) => (String(args[0].url ?? args[0]).endsWith('/assistant/advice') ? Promise.resolve(new Response(JSON.stringify(advice), { status: 200, headers: { 'Content-Type': 'application/json' } })) : real(...args));
  });
  await press('Предложить настройки');
  await p.waitForSelector('[data-advice-choices]');
  await t('advice: only allowed differences are offered', async () => same(await count('[data-advice-choices] input[type=checkbox]'), 2));
  await p.$$eval('[data-advice-choices] input[type=checkbox]', (n) => n[1].click());
  await press('Проверить выбранное');
  await waitText('Зависимости —');
  await shot('p03-advice-1440.png');
  await press('Заполнить форму');
  await p.waitForFunction((sel) => document.querySelector(sel).value === 'PERCENT', {}, field('format'));
  await t('advice: picked field is filled, checked impact is shown', async () => same([await $value(field('flow')), (await $text('[data-impact-message]')).includes('Поля —')].join(), 'NONE,true'));
  await press('Отменить подстановку');
  await p.waitForFunction((sel) => document.querySelector(sel).value === 'MONEY', {}, field('format'));
  await t('advice: undo returns the form and the answer made for it', async () => same(await count('[data-advice-choices]'), 1));

  // Удаление: группу нельзя.
  await open(`/pl-categories/${root}/edit`, field('name'));
  await press('Удалить');
  await waitText('Статью нельзя удалить');
  await t('delete: group explains the refusal', () => has('вложенная статья', 'Вложенные статьи — в списке статей'));
  await press('Понятно');

  // Импорт из файла.
  const tree = await p.evaluate(async () => (await fetch('/pl-categories/export/json')).json());
  const node = tree.categories.find((i) => i.name === NOTE);
  await open('/pl-categories/import', 'input[type=file]');
  await p.waitForSelector('[data-template-origin]');
  await shot('p04-import-1440.png');
  const send = async (name, text) => {
    await p.waitForSelector('input[type=file]:enabled');
    file(name, text);
    const [chooser] = await Promise.all([p.waitForFileChooser(), p.click('input[type=file]')]);
    await chooser.accept([path.join(os.tmpdir(), name)]);
    await p.click('form[aria-label="Из файла"] button[type=submit]');
  };
  await send('pl.json', '{');
  await p.waitForSelector('form[aria-label="Из файла"] .alert-danger');
  await send('pl.json', JSON.stringify({ ...tree, categories: [node] }));
  await waitText('Изменений нет');
  await t('import: corrected file with the same name is accepted', async () => same(await count('form[aria-label="Из файла"] .alert-danger'), 0));
  node.weightInParent = '-1.0000';
  node.name = `${NOTE} группа`;
  node.children.push({ ...node.children[0], name: `${NOTE} новая`, code: null, formula: null, type: 'LEAF_INPUT' });
  await send('pl.json', JSON.stringify({ ...tree, categories: [node] }));
  await waitText('Будут созданы');
  await t('import: preview shows both parts', () => has(`${NOTE} новая`, 'Меняет отчёт', 'Также обновить существующие статьи (1)'));
  await t('import: adding alone keeps the old parent name', () => has(`${NOTE} / ${NOTE} новая`));
  await p.click('[aria-label="Предпросмотр"] input[type=checkbox]');
  await t('import: with update the new path follows the renamed parent', () => has(`${NOTE} группа / ${NOTE} новая`));
  await shot('p05-preview-1440.png');
  await leaveBy('Импортировать');
  await p.waitForSelector('[data-category]');
  await t('import: result is reported on the list', () => has('создано 1, обновлено 1', `${NOTE} новая`));

  // Шаблон и сопоставление: только просмотр, дерево стенда не меняем.
  await open('/pl-categories/import?source=template', '[data-template-origin]');
  await p.waitForSelector('[aria-label="Предпросмотр"], .alert-danger');
  await t('template: preview or refusal is shown', async () => (await count('[aria-label="Предпросмотр"], .alert-danger')) > 0);
  await shot('p06-template-1440.png');
  await open('/pl-categories/import/template-mapping', 'form.card');
  await t('mapping: counts are shown', () => has('Уже есть по коду', 'Не сопоставлено'));
  await shot('p07-mapping-1440.png');

  // Телефон.
  await p.setViewport({ width: 390, height: 844 });
  for (const [name, url, ready] of [['new', '/pl-categories/new', field('name')], ['edit', `/pl-categories/${child}/edit`, field('name')], ['import', '/pl-categories/import?source=template', '[data-template-origin]'], ['mapping', '/pl-categories/import/template-mapping', 'form.card']]) {
    await open(url, ready);
    await t(`390: ${name} fits`, fits);
    await shot(`p1-${name}-390.png`);
  }
  await p.setViewport({ width: 1440, height: 1000 });

  // Уборка через форму: вложенные, затем корень.
  for (const id of [child, await rowId(`${NOTE} новая`), root]) {
    await open(`/pl-categories/${id}/edit`, field('name'));
    await press('Удалить');
    await waitText('Удалить статью?');
    await Promise.all([p.waitForNavigation({ waitUntil: 'networkidle0' }), p.click('.modal .btn-danger, [role="dialog"] .btn-danger')]);
  }
  await t('delete: all test categories are gone', async () => same(await p.evaluate(async (s) => (await (await fetch('/api/finance/pl-categories')).json()).items.filter((i) => i.name.startsWith(s)).length, NOTE), 0));

  await t('no page errors', async () => errs.length === 0 || errs.join('; '));

  await browser.close();
  console.log(`${passed} passed, ${failed} failed`);
  process.exit(failed ? 1 : 0);
})().catch(async (e) => {
  // Где остановились: адрес и сообщения страницы.
  if (page) console.error('STUCK', page.url(), await page.$$eval('.alert, .invalid-feedback, h1', (n) => n.map((x) => x.textContent.trim()).join(' | ')).catch(() => ''));
  // Статьи этого прогона (имя с его меткой): вложенные раньше родителей.
  if (page) {
    await page.goto('http://localhost/pl-categories/').then(() => page.evaluate(async (note) => {
      const { csrfToken } = JSON.parse(document.querySelector('[data-island="pl-categories"]').dataset.props);
      const { items } = await (await fetch('/api/finance/pl-categories')).json();
      for (const { id } of items.filter((i) => i.name.startsWith(note)).reverse()) {
        await fetch(`/api/finance/pl-categories/${id}`, { method: 'DELETE', headers: { 'X-CSRF-Token': csrfToken } });
      }
    }, NOTE)).catch(() => {});
  }
  console.error(e);
  process.exit(1);
});
