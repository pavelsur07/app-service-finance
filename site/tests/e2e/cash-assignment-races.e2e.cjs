// Конкурирующие ответы на экране «Разнести операции»: ответы сервера задерживаются в браузере, виджет настоящий.
// Стенд, переменные и запуск — как у cash-assignment.e2e.cjs. Статьи не назначает.
const puppeteer = require('puppeteer');

const { BASE, EMAIL, IMPORT_ID } = process.env;
const PAGE = `${BASE}/finance/cash-transactions/assign?importId=${IMPORT_ID}`;

(async () => {
  const browser = await puppeteer.launch({ executablePath: '/usr/bin/chromium-browser', args: ['--no-sandbox', '--disable-dev-shm-usage'] });
  const p = await browser.newPage();
  await p.setViewport({ width: 1440, height: 1000 });
  const errs = [];
  p.on('pageerror', (e) => errs.push(e.message));
  let failed = 0;
  const t = async (name, fn) => {
    let r;
    try { r = await fn(); } catch (e) { r = e.message; }
    if (r !== true) failed += 1;
    console.log(r === true ? 'OK  ' : 'FAIL', name, r === true ? '' : r);
  };
  const text = () => p.evaluate(() => document.body.innerText.replace(/\s+/g, ' '));
  const waitText = (part) => p.waitForFunction((s) => document.body.innerText.replace(/\s+/g, ' ').includes(s), { timeout: 8000 }, part).then(() => true);
  const click = async (label, scope = 'body') => {
    const el = await p.waitForFunction((s, l) => [...document.querySelectorAll(`${s} button, ${s} a`)].find((n) => n.innerText.trim().startsWith(l) && n.offsetParent !== null && !n.matches(':disabled') && !n.closest('[inert]')), { timeout: 8000 }, scope, label);
    await el.evaluate((n) => n.click());

    return true;
  };
  const group = (part) => p.evaluate((s) => {
    const box = [...document.querySelectorAll('input[aria-label^="Выбрать группу"]')].find((n) => n.getAttribute('aria-label').includes(s));

    return box ? (box.disabled ? 'недоступна' : (box.click(), true)) : 'нет группы';
  }, part);
  const idle = () => p.waitForFunction(() => document.querySelector('[aria-busy="false"]') !== null, { timeout: 8000 });
  /** Задержать ответы, чей адрес содержит `part`; `release` отдаёт их: как есть или ошибкой 500. */
  const hold = (part) => p.evaluate((s) => {
    const send = window.realFetch ?? window.fetch;
    window.realFetch = send;
    window.held = [];
    window.sent = [];
    window.fetch = (input, init) => {
      const url = typeof input === 'string' ? input : input.url;
      window.sent.push({ url, method: init?.method ?? 'GET' });
      if (!url.includes(s)) return send(input, init);

      return new Promise((resolve, reject) => {
        const aborted = () => reject(new DOMException('Aborted', 'AbortError'));
        init?.signal?.addEventListener('abort', aborted);
        window.held.push((fail) => (fail ? resolve(new Response('{}', { status: 500 })) : send(input, { ...init, signal: undefined }).then(resolve, reject)));
      });
    };
  }, part);
  const heldCount = (n) => p.waitForFunction((k) => window.held.length >= k, { timeout: 8000 }, n);
  const release = async (fail = false) => {
    await p.evaluate((f) => { window.held.forEach((give) => give(f)); }, fail);
    await new Promise((r) => { setTimeout(r, 700); });
  };
  const open = async () => {
    await p.goto(PAGE, { waitUntil: 'networkidle0' });
    await waitText('Со статьёй');
  };

  await p.goto(`${BASE}/login`);
  await p.type('input[name="_username"]', EMAIL);
  await p.type('input[name="_password"]', 'password');
  await Promise.all([p.waitForNavigation({ waitUntil: 'domcontentloaded' }), p.click('button[type=submit]')]);

  await open();
  await t('Назад на страницу 3: пока ответ задержан, короткая вкладка не меняет адрес', async () => {
    await p.evaluate(() => {
      const current = location.href;
      const previous = new URL(current);
      previous.searchParams.set('page', '3');
      history.replaceState(null, '', previous);
      history.pushState(null, '', current);
    });
    await hold('/assignment-queue?');
    await p.goBack();
    await heldCount(1);
    await p.waitForSelector('[aria-busy="true"]');
    await p.evaluate(() => new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(() => resolve()))));

    return new URL(p.url()).searchParams.get('page') === '3';
  });

  for (const fail of [false, true]) {
    await open();
    await t(`группа грузится, вкладку сменили: в новой вкладке можно выбирать (${fail ? 'ошибка' : 'ответ'} позже)`, async () => {
      await hold('group=');
      await group('реклама');
      await heldCount(1);
      await click('Нужен выбор');
      await waitText('Банк · возврат комиссии');
      await idle();
      const states = await p.evaluate(() => [...document.querySelectorAll('input[aria-label^="Выбрать группу"]')].filter((n) => n.title === '').map((n) => n.disabled));

      return (states.length > 0 && states.every((off) => !off)) || `недоступны: ${JSON.stringify(states)}`;
    });
    await t(`поздн${fail ? 'яя ошибка' : 'ий ответ'} прежнего отбора ничего не меняет`, async () => {
      await release(fail);
      const now = await text();

      return (now.includes('Выбрано 0') && (await p.$('.alert-danger')) === null) || now.slice(0, 600);
    });
  }

  await open();
  await t('медленная вкладка А, быстрая Б: на экране Б', async () => {
    await hold('tab=suggested');
    await click('Есть предложение');
    await heldCount(1);
    await click('Недоступны');
    await waitText('В этой вкладке пусто');
    await release();

    return (await text()).includes('В этой вкладке пусто');
  });
  await open();
  await t('пока грузится вкладка, прежние строки недоступны', async () => {
    await hold('tab=choice');
    await click('Нужен выбор');
    await heldCount(1);
    const inert = await p.evaluate(() => document.querySelector('[aria-busy="true"]')?.hasAttribute('inert') ?? false);
    await release();

    return inert && waitText('Банк · возврат комиссии');
  });
  await open();
  await t('группа минус одна операция: в план уходит ровно остаток', async () => {
    await group('реклама');
    await waitText('Выбрано 2');
    await click('Операции', '[aria-label="Вид списка"]');
    await p.waitForFunction(() => document.querySelectorAll('input[aria-label^="Выбрать операцию"]').length === 6, { timeout: 8000 });
    await idle();
    await p.evaluate(() => [...document.querySelectorAll('input[aria-label^="Выбрать операцию"]')].find((n) => n.checked).click());
    await waitText('Выбрано 1');
    await click('Реклама', 'aside');

    return waitText('Получат статью: 1');
  });
  await t('план закрыли и открыли с другим составом: старого состава нет', async () => {
    await click('Отмена', '.modal');
    await click('Снять выбор');
    for (const index of [0, 1]) {
      const box = await p.evaluateHandle((i) => [...document.querySelectorAll('input[aria-label^="Выбрать операцию"]')].filter((n) => n.closest('li').innerText.includes('реклама'))[i], index);
      await box.click();
    }
    await waitText('Выбрано 2');
    await click('Реклама', 'aside');

    return waitText('Получат статью: 2');
  });
  await t('двойной клик по «Назначить» — один запрос', async () => {
    await hold('/confirm');
    await p.evaluate(() => { const b = [...document.querySelectorAll('.modal button')].find((n) => n.innerText.startsWith('Назначить (')); b.click(); b.click(); });
    await heldCount(1);
    const n = await p.evaluate(() => window.held.length);
    await release(true);

    return n === 1 && waitText('Ответ не получен');
  });
  await t('ошибок в консоли нет', async () => errs.length === 0 || errs.join(' | '));
  await browser.close();
  process.exit(failed > 0 ? 1 : 0);
})();
