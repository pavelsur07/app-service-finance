// Браузерный сценарий «Разнести операции» на поднятом стенде (не входит в phpunit).
// Данные — контрольная выписка App\Tests\Support\Cash\ControlStatement (seed, import, classify), пароль владельца `password`.
// BASE — адрес на localhost: ключ повтора берётся из crypto.randomUUID, ему нужен безопасный контекст.
// Запуск в сети контейнера приложения:
//   docker run --rm --network container:<приложение> -e NODE_PATH=/usr/src/app/node_modules -e BASE=http://localhost:8080 \
//     -e EMAIL=<почта> -e IMPORT_ID=<uuid> -v $PWD:/site -v <папка>:/shots -w /site --entrypoint node zenika/alpine-chrome:with-puppeteer \
//     tests/e2e/cash-assignment.e2e.cjs /shots
// Сценарий назначает и отменяет статьи — только на стенде.
const path = require('path');
const puppeteer = require('puppeteer');

const { BASE, EMAIL, IMPORT_ID } = process.env;
const SHOTS = process.argv[2] || '';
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
  const shot = (name) => (SHOTS ? p.screenshot({ path: path.join(SHOTS, name) }) : null);
  const text = () => p.evaluate(() => document.body.innerText.replace(/\s+/g, ' '));
  const waitText = (part) => p.waitForFunction((s) => document.body.innerText.replace(/\s+/g, ' ').includes(s), { timeout: 8000 }, part).then(() => true);
  // Видимая кнопка по началу подписи: панель статьи есть и на странице, и в окне телефона.
  const click = async (label, scope = 'body') => {
    const done = await p.waitForFunction((s, l) => {
      const el = [...document.querySelectorAll(`${s} button, ${s} a`)].find((n) => n.innerText.trim().startsWith(l) && n.offsetParent !== null && !n.matches(':disabled'));
      el?.click();
      return Boolean(el);
    }, { timeout: 8000 }, scope, label);
    return done.jsonValue();
  };
  const pickGroup = (part) => p.evaluate((s) => {
    const box = [...document.querySelectorAll('input[aria-label^="Выбрать группу"]')].find((n) => n.getAttribute('aria-label').includes(s) && !n.disabled);
    box?.click();
    return Boolean(box) || 'нет группы';
  }, part);
  const open = async () => {
    await p.goto(PAGE, { waitUntil: 'networkidle0' });
    await waitText('Со статьёй');
  };

  await p.goto(`${BASE}/login`);
  await p.type('input[name="_username"]', EMAIL);
  await p.type('input[name="_password"]', 'password');
  // Ждём фоновые запросы главной: сессия в Redis без блокировки, и запрос, начатый до выдачи нового CSRF-токена,
  // при записи затирает его. Гонка общая для всех страниц с токеном в сессии, не только для этой.
  await Promise.all([p.waitForNavigation({ waitUntil: 'networkidle0' }), p.click('button[type=submit]')]);

  await open();
  await t('после загрузки: 3 со статьёй, 6 без статьи', () => waitText('Со статьёй 3 · Без статьи 6'));
  await shot('01-groups-1440.png');
  await t('группа «реклама» выбирается целиком', async () => (await pickGroup('реклама')) === true && waitText('Выбрано 2 · −25 000 ₽'));
  await t('статья → план с точным составом', async () => (await click('Реклама', 'aside')) && waitText('Получат статью: 2 · −25 000 ₽'));
  await shot('02-plan-1440.png');
  await t('Escape закрывает план, выбор остаётся', async () => {
    await p.keyboard.press('Escape');
    await p.waitForFunction(() => !document.querySelector('.modal'));
    return waitText('Выбрано 2');
  });

  // Ответ на первое подтверждение теряется уже после записи на сервере; повтор идёт с тем же ключом.
  await t('потерянный ответ: повтор не назначает дважды', async () => {
    await p.evaluate(() => {
      const send = window.fetch;
      const keys = [];
      window.fetch = async (url, init) => {
        const response = await send(url, init);
        if (String(url).endsWith('/confirm')) {
          keys.push(JSON.parse(init.body).key);
          window.confirmKeys = keys;
          if (keys.length === 1) throw new TypeError('Failed to fetch');
        }
        return response;
      };
    });
    await click('Реклама', 'aside');
    await click('Назначить (2)', '.modal');
    await waitText('Ответ не получен');
    await shot('03-lost-response-1440.png');
    await click('Повторить', '.modal');
    await waitText('Со статьёй 5 · Без статьи 4');
    const keys = await p.evaluate(() => window.confirmKeys);
    return (keys.length === 2 && keys[0] === keys[1]) || JSON.stringify(keys);
  });
  await open();
  await t('после перезагрузки назначение можно отменить', () => waitText('Последнее назначение: «Реклама» · 2 операции · −25 000 ₽'));
  await shot('04-assigned-1440.png');
  await t('отмена возвращает 6 без статьи', async () => (await click('Отменить')) && waitText('Со статьёй 3 · Без статьи 6'));
  await t('вид «Операции»: 6 строк', async () => {
    await click('Операции', '[aria-label="Вид списка"]');
    await p.waitForFunction(() => document.querySelectorAll('input[aria-label^="Выбрать операцию"]').length === 6, { timeout: 8000 });
    return p.url().includes('view=rows') || p.url();
  });

  await t('пустая вкладка объясняет, куда идти', async () => (await click('Недоступны')) && waitText('В этой вкладке пусто'));
  await t('ошибка сети: сообщение и повтор', async () => {
    await p.setOfflineMode(true);
    await click('Нужен выбор');
    await waitText('Нет связи с сервером.');
    await p.setOfflineMode(false);
    await click('Повторить');
    return waitText('Банк · возврат комиссии');
  });
  // Компанию сменили в соседней вкладке: ответ очереди — уже по другой.
  await t('чужая компания: строк и выбора статьи нет', async () => {
    await p.evaluate(() => {
      const send = window.fetch;
      window.fetch = async (url, init) => {
        const response = await send(url, init);
        if (!String(url).includes('/assignment-queue')) return response;
        return new Response(JSON.stringify({ ...await response.json(), company_id: '00000000-0000-4000-8000-000000000000' }), { status: 200 });
      };
    });
    await click('Все без статьи');
    await waitText('Активна другая компания.');
    return p.evaluate(() => document.querySelectorAll('input[type=checkbox], .dds-tree').length === 0);
  });

  await p.setViewport({ width: 390, height: 844, isMobile: true, hasTouch: true });
  await open();
  await t('390 px: страница не шире экрана', async () => {
    const width = await p.evaluate(() => document.documentElement.scrollWidth);
    return width <= 390 || width;
  });
  await shot('05-groups-390.png');
  await t('390 px: полоса выбора и статья в окне', async () => {
    await pickGroup('реклама');
    await click('Выбрать статью');
    await p.waitForSelector('.modal .dds-tree');
    await shot('06-category-390.png');
    await click('Реклама', '.modal');
    return waitText('Получат статью: 2 · −25 000 ₽');
  });
  await shot('07-plan-390.png');
  await t('390 px: из назначения — отключённый черновик правила', async () => {
    await click('Назначить (2)', '.modal');
    await waitText('Со статьёй 5 · Без статьи 4');
    await waitText('Создать правило');
    // Клик после возврата из evaluate: переход обрывает контекст страницы.
    await Promise.all([p.waitForNavigation(), p.evaluate(() => {
      const link = [...document.querySelectorAll('a')].find((n) => n.innerText.trim() === 'Создать правило');
      setTimeout(() => link.click(), 0);
    })]);
    await waitText('Правило из назначения');
    await waitText('Яндекс · облачный сервис · без статьи — правило не возьмёт');
    const width = await p.evaluate(() => document.documentElement.scrollWidth);
    return width <= 390 || width;
  });
  await shot('08-rule-390.png');
  await t('ошибок в консоли нет', async () => errs.length === 0 || errs.join(' | '));
  if (failed > 0) console.log((await text()).slice(0, 1500));

  await browser.close();
  process.exit(failed > 0 ? 1 : 0);
})();
