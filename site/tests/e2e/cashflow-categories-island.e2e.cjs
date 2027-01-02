// Браузерный сценарий раздела «Категории ДДС» (форма, удаление, загрузка JSON, эталон группы) на поднятом стенде (не входит в phpunit).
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
  const field = (name) => `#cashflow-category-${name}`;
  const rowId = (name) => p.evaluate(async (s) => (await (await fetch('/api/cash/cashflow-categories')).json()).items.find((i) => i.name === s)?.id ?? null, name);
  const pickParent = async (name) => {
    await p.click(field('parent'));
    await p.waitForSelector('[role="tree"]');
    await p.type('input[role="combobox"]', name);
    await p.keyboard.press('Enter');
    await p.waitForFunction((sel, s) => document.querySelector(sel).textContent.includes(s), {}, field('parent'), name);
  };

  // Новая корневая статья.
  await open('/cashflow-categories/new', field('name'));
  await press('Сохранить');
  await t('new: empty name is refused at the field', async () => same(await $text(`${field('name')}-error`), 'Введите наименование.'));
  await p.type(field('name'), NOTE);
  await p.type(field('code'), 'код');
  await p.select(field('flowKind'), 'INVESTING');
  await press('Сохранить');
  await p.waitForSelector(`${field('code')}-error`);
  await t('new: server error lands at the code field, input stays', async () => same(await $value(field('name')), NOTE));
  await shot('c01-new-1440.png');
  await p.$eval(field('code'), (n) => { n.focus(); n.select(); });
  await p.keyboard.press('Backspace');
  await leaveBy('Сохранить');
  await p.waitForSelector('[data-category]');
  await t('new: list shows the result', () => has('Статья добавлена.', NOTE));
  const root = await rowId(NOTE);

  // Вложенная: родитель из адреса, вид деятельности наследуется.
  await open(`/cashflow-categories/new?parent=${root}`, field('name'));
  await t('child: parent is preselected, flow kind is locked', async () => same([(await $text(field('parent'))).includes(NOTE), await p.$eval(field('flowKind'), (n) => n.disabled)].join(), 'true,true'));
  await p.type(field('name'), `${NOTE} вложенная`);
  await leaveBy('Сохранить');
  await p.waitForSelector('[data-category]');
  const child = await rowId(`${NOTE} вложенная`);

  // Правка: отцепить от родителя и вернуть.
  await open(`/cashflow-categories/${child}/edit`, field('name'));
  await t('edit: inherited flow kind is shown', async () => same(await $value(field('flowKind')), 'INVESTING'));
  await p.click(field('parent'));
  await p.waitForSelector('.vf-reference-window [role="treeitem"][value=""]');
  await p.click('.vf-reference-window [role="treeitem"][value=""]');
  await t('edit: picked root is shown', async () => same(await $text(field('parent')), 'Корневая статья'));
  await t('edit: root category chooses its own flow kind', async () => same(await p.$eval(field('flowKind'), (n) => n.disabled), false));
  await pickParent(NOTE);
  await p.type(field('description'), 'Проверка');
  await shot('c02-edit-1440.png');
  await leaveBy('Сохранить');
  await p.waitForSelector('[data-category]');
  await open(`/cashflow-categories/${child}/edit`, field('name'));
  await t('edit: description and parent are saved', async () => same([await $value(field('description')), (await $text(field('parent'))).includes(NOTE)].join(), 'Проверка,true'));

  // Удаление: группу нельзя, лист можно.
  await open(`/cashflow-categories/${root}/edit`, field('name'));
  await press('Удалить');
  await waitText('Статью нельзя удалить');
  await t('delete: group explains the refusal', () => has('дочерние статьи'));
  await press('Понятно');

  // Загрузка JSON.
  const tree = await p.evaluate(async () => (await fetch('/cashflow-categories/export/json')).json());
  const node = tree.find((i) => i.id === root);
  await open('/cashflow-categories/import', 'input[type=file]');
  const send = async (name, text) => { await (await p.$('input[type=file]')).uploadFile(file(name, text)); await press('Показать предпросмотр'); };
  await send('bad.json', '{');
  await p.waitForSelector('.alert-danger');
  await t('import: broken file is refused in place', () => has('не JSON'));
  await send('same.json', JSON.stringify([node]));
  // Тот же путь, новое содержимое: выбор через окно браузера, как у человека.
  const samePath = async (text) => {
    await p.waitForSelector('input[type=file]:enabled');
    file('same.json', text);
    const [chooser] = await Promise.all([p.waitForFileChooser(), p.click('input[type=file]')]);
    await chooser.accept([path.join(os.tmpdir(), 'same.json')]);
    await press('Показать предпросмотр');
  };
  await samePath('{');
  await waitText('не JSON');
  await samePath(JSON.stringify([node]));
  await waitText('Изменений нет');
  await t('import: corrected file with the same name is accepted', async () => same(await count('.alert-danger'), 0));
  await t('import: unchanged file has nothing to apply', async () => same(await p.$$eval('button', (n) => n.filter((b) => b.textContent === 'Применить').length), 0));
  node.children[0].name = `${NOTE} из файла`;
  node.children.push({ name: `${NOTE} новая` });
  await send('changed.json', JSON.stringify([node]));
  await waitText('Добавится');
  await t('import: preview names both changes', () => has(`${NOTE} новая`, `${NOTE} вложенная → ${NOTE} из файла`));
  await shot('c03-import-1440.png');
  await leaveBy('Применить');
  await p.waitForSelector('[data-category]');
  await t('import: result is reported on the list', () => has('добавлено 1, изменено 1', `${NOTE} новая`));

  // Эталон группы: только просмотр, план стенда не применяем.
  await open('/cashflow-categories/group-chart', '[aria-label="Не сопоставлено"]');
  await t('group chart: plan and own categories without code', () => has('План синхронизации', `${NOTE} новая`));
  await shot('c04-chart-1440.png');

  // Телефон.
  await p.setViewport({ width: 390, height: 844 });
  for (const [name, url, ready] of [['new', '/cashflow-categories/new', field('name')], ['edit', `/cashflow-categories/${child}/edit`, field('name')], ['import', '/cashflow-categories/import', 'input[type=file]'], ['chart', '/cashflow-categories/group-chart', '[aria-label="Не сопоставлено"]']]) {
    await open(url, ready);
    await t(`390: ${name} fits`, fits);
    await shot(`c1-${name}-390.png`);
  }
  await p.setViewport({ width: 1440, height: 1000 });

  // Уборка через форму: вложенные, затем корень.
  for (const id of [child, await rowId(`${NOTE} новая`), root]) {
    await open(`/cashflow-categories/${id}/edit`, field('name'));
    await press('Удалить');
    await waitText('Удалить статью?');
    await Promise.all([p.waitForNavigation({ waitUntil: 'networkidle0' }), p.click('.modal .btn-danger, [role="dialog"] .btn-danger')]);
  }
  await t('delete: all test categories are gone', async () => same(await p.evaluate(async (s) => (await (await fetch('/api/cash/cashflow-categories')).json()).items.filter((i) => i.name.startsWith(s)).length, NOTE), 0));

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
