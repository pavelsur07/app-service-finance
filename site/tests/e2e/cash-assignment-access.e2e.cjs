// Доступ на экране «Разнести операции»: только чтение, закрытый период, конфликт, смена компании, старая загрузка.
// Запуск — как у cash-assignment.e2e.cjs. Нужны четыре владельца контрольной выписки (пароль `password`):
//   EMAIL, IMPORT_ID — владелец двух компаний; READER — участник первой с ролью «Финансы: чтение»;
//   CLOSED, CLOSED_IMPORT — операции 03 и 04 раньше границы закрытого периода;
//   OLD, OLD_IMPORT — загрузка, у операций которой нет import_log_id.
const path = require('path');
const puppeteer = require('puppeteer');

const env = process.env;
const SHOTS = process.argv[2] || '';
const PAGE = '/finance/cash-transactions/assign';

(async () => {
  const browser = await puppeteer.launch({ executablePath: '/usr/bin/chromium-browser', args: ['--no-sandbox', '--disable-dev-shm-usage'] });
  let failed = 0;
  const errs = [];
  const t = async (name, fn) => {
    let r;
    try { r = await fn(); } catch (e) { r = e.message; }
    if (r !== true) failed += 1;
    console.log(r === true ? 'OK  ' : 'FAIL', name, r === true ? '' : r);
  };
  const tools = (p) => {
    const text = () => p.evaluate(() => document.body.innerText.replace(/\s+/g, ' '));

    return {
      p,
      text,
      waitText: (part) => p.waitForFunction((s) => document.body.innerText.replace(/\s+/g, ' ').includes(s), { timeout: 8000 }, part).then(() => true),
      click: async (label, scope = 'body') => {
        const el = await p.waitForFunction((s, l) => [...document.querySelectorAll(`${s} button, ${s} a`)].find((n) => n.innerText.trim().startsWith(l) && n.offsetParent !== null && !n.matches(':disabled')), { timeout: 8000 }, scope, label);
        await el.evaluate((n) => n.click());
      },
      group: (part) => p.evaluate((s) => [...document.querySelectorAll('input[aria-label^="Выбрать группу"]')].find((n) => n.getAttribute('aria-label').includes(s))?.click(), part),
      open: async (importId, query = '') => {
        await p.goto(`${env.BASE}${PAGE}?importId=${importId}${query}`, { waitUntil: 'networkidle0' });
        await p.waitForFunction(() => document.body.innerText.includes('Со статьёй'), { timeout: 8000 });
      },
      wide: async () => {
        const width = await p.evaluate(() => document.documentElement.scrollWidth);

        return width <= 390 || `ширина ${width}`;
      },
      size: (width) => p.setViewport(width === 390 ? { width, height: 844, isMobile: true, hasTouch: true } : { width, height: 1000 }),
      shot: (name) => (SHOTS ? p.screenshot({ path: path.join(SHOTS, name) }) : null),
    };
  };
  const login = async (email) => {
    const context = await browser.createBrowserContext();
    const p = await context.newPage();
    p.on('pageerror', (e) => errs.push(e.message));
    await p.setViewport({ width: 1440, height: 1000 });
    await p.goto(`${env.BASE}/login`);
    await p.type('input[name="_username"]', email);
    await p.type('input[name="_password"]', 'password');
    await Promise.all([p.waitForNavigation({ waitUntil: 'domcontentloaded' }), p.click('button[type=submit]')]);

    return { ...tools(p), context };
  };

  const reader = await login(env.READER);
  for (const width of [1440, 390]) {
    await reader.size(width);
    await t(`только чтение, ${width} px: операции видны, менять нечем`, async () => {
      await reader.open(env.IMPORT_ID, '&view=rows');
      const now = await reader.text();
      const controls = await reader.p.evaluate(() => document.querySelectorAll('input[type=checkbox], aside[aria-label="Статья"]').length);
      await reader.shot(`10-reader-${width}.png`);

      return (now.includes('реклама') && controls === 0 && !now.includes('Создать правило') && !now.includes('Выберите статью')) || `${controls}: ${now.slice(0, 400)}`;
    });
  }
  await t('только чтение, 390 px: страница не шире экрана', reader.wide);
  await t('только чтение: сервер отклоняет назначение и правило', async () => {
    const got = await reader.p.evaluate(async () => {
      const token = JSON.parse(document.querySelector('[data-island="cash-assignment"]').dataset.props).csrfToken;
      const headers = { 'Content-Type': 'application/json', 'X-CSRF-Token': token };
      const batch = await fetch('/api/cash/assignment-batches', { method: 'POST', headers, body: '{}' });
      const rule = await fetch('/api/cash/auto-rules/save', { method: 'POST', headers, body: '{}' });
      const form = await fetch('/finance/cash-auto-rules/new');

      return [batch.status, rule.status, form.status];
    });

    return JSON.stringify(got.slice(0, 2)) === '[403,403]' || JSON.stringify(got);
  });

  const closed = await login(env.CLOSED);
  for (const width of [1440, 390]) {
    await closed.size(width);
    await t(`закрытый период, ${width} px: причина видна, выбрать нельзя`, async () => {
      await closed.open(env.CLOSED_IMPORT, '&view=rows&tab=unavailable');
      await closed.waitText('Период закрыт, открыт с');
      const boxes = await closed.p.evaluate(() => [...document.querySelectorAll('input[aria-label^="Выбрать операцию"]')].map((n) => n.disabled));
      await closed.shot(`11-closed-${width}.png`);

      return (boxes.length === 2 && boxes.every(Boolean)) || JSON.stringify(boxes);
    });
  }
  await t('закрытый период, 390 px: страница не шире экрана', closed.wide);
  await closed.size(1440);
  await t('закрытый период: группа целиком не выбирается', async () => {
    await closed.open(env.CLOSED_IMPORT, '&tab=unavailable');
    await closed.waitText('Нет доступных операций');

    return closed.p.evaluate(() => [...document.querySelectorAll('input[aria-label^="Выбрать группу"]')].every((n) => n.disabled));
  });

  const owner = await login(env.EMAIL);
  await t('конфликт: коллега разнёс строку раньше — ничего не записано, причина видна', async () => {
    await owner.open(env.IMPORT_ID);
    await owner.group('реклама');
    await owner.waitText('Выбрано 2');
    await owner.click('Реклама', 'aside');
    await owner.waitText('Получат статью: 2');
    // Соседняя вкладка того же пользователя назначает одну из двух операций.
    await owner.p.evaluate(async () => {
      const token = JSON.parse(document.querySelector('[data-island="cash-assignment"]').dataset.props);
      const headers = { 'Content-Type': 'application/json', 'X-CSRF-Token': token.csrfToken };
      const { rows } = await (await fetch('/api/cash/assignment-queue?view=rows')).json();
      const row = rows.find((r) => r.description.includes('счёт 101'));
      const plan = await (await fetch('/api/cash/assignment-batches', { method: 'POST', headers, body: JSON.stringify({ category_id: token.categories.find((c) => c.name === 'Аренда').id, ids: [row.id] }) })).json();
      await fetch(`/api/cash/assignment-batches/${plan.id}/confirm`, { method: 'POST', headers, body: JSON.stringify({ key: crypto.randomUUID(), ids: [row.id] }) });
    });
    await owner.click('Назначить (2)', '.modal');
    await owner.waitText('Со статьёй 4 · Без статьи 5');
    await owner.shot('12-conflict-1440.png');
    const now = await owner.text();

    return (now.includes('Выбрано 1') && (await owner.p.$('.alert-danger')) !== null) || now.slice(0, 700);
  });
  await t('компанию сменили в соседней вкладке: план не применяется', async () => {
    await owner.open(env.IMPORT_ID);
    await owner.group('облачный');
    await owner.waitText('Выбрано 1');
    await owner.click('Реклама', 'aside');
    await owner.waitText('Получат статью: 1');
    const other = await owner.context.newPage();
    await other.goto(`${env.BASE}/finance/cash-transactions/`, { waitUntil: 'networkidle0' });
    await Promise.all([other.waitForNavigation({ waitUntil: 'networkidle0' }), other.evaluate(() => {
      const select = document.querySelector('select[name="company_id"]');
      select.value = [...select.options].find((o) => !o.selected).value;
      select.form.requestSubmit();
    })]);
    // Фоновая вкладка не перерисовывается, и ожидание текста в ней не срабатывает.
    await owner.p.bringToFront();
    await owner.click('Назначить (1)', '.modal');
    await owner.waitText('Активна другая компания');
    await owner.shot('13-company-1440.png');
    const rows = await owner.p.evaluate(() => document.querySelectorAll('input[aria-label^="Выбрать"]').length);
    // Вернуть компанию и убедиться, что операция осталась без статьи.
    await Promise.all([other.waitForNavigation({ waitUntil: 'networkidle0' }), other.evaluate(() => {
      const select = document.querySelector('select[name="company_id"]');
      select.value = [...select.options].find((o) => !o.selected).value;
      select.form.requestSubmit();
    })]);
    await owner.open(env.IMPORT_ID);

    return (rows === 0 && owner.waitText('Со статьёй 4 · Без статьи 5')) || `строк для выбора: ${rows}`;
  });

  const old = await login(env.OLD);
  for (const width of [1440, 390]) {
    await old.size(width);
    await t(`старая загрузка, ${width} px: объяснение и переход в реестр`, async () => {
      await old.open(env.OLD_IMPORT);
      await old.waitText('У старых загрузок связь с операциями не сохранена');
      await old.shot(`14-old-${width}.png`);

      return true;
    });
  }
  await t('старая загрузка: в реестре операции на месте', async () => {
    await Promise.all([old.p.waitForNavigation({ waitUntil: 'networkidle0' }), old.click('К операциям ДДС')]);

    return old.waitText('Арендодатель');
  });
  await t('ошибок в консоли нет', async () => errs.length === 0 || errs.join(' | '));
  await browser.close();
  process.exit(failed > 0 ? 1 : 0);
})();
