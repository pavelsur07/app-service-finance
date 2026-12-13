const { chromium } = require('/workspace/apps/admin/node_modules/playwright');
const fs = require('fs');
const { strict: assert } = require('node:assert');
const entries = JSON.parse(
  fs.readFileSync('/build/.vite/entrypoints.json'),
).entryPoints;
const id = '11111111-2222-4333-8444-555555555555';
const scope = (name, i) => ({
  name,
  id: 'grant' + i,
  client_id: 'client' + i,
  client: 'Клиент ' + i,
  company_id: 'id' + i,
  permission: 'write',
  assigned: 'read',
  manageable: true,
  version: 1,
  consent_id: 'consent',
});
const data = {
  actor: 'manager',
  manager: true,
  locked: false,
  csrf: 'test',
  page: 1,
  more: false,
  companies: { own: 'Своя фирма', two: 'Магазин' },
  team: { manager: 'head@example.test', worker: 'user@example.test' },
  assignments: { grant1: { manager: 'read' } },
  stats: { clients: 2, companies: 2, vacant: 0, expiring: 0 },
  clients: [scope('Альфа', 1), scope('Альфа', 2)],
  invites: [],
  events: [],
  history: [],
  contract: {
    email: 'team@example.test',
    consent_id: 'active',
    version: 1,
    suspended: false,
    until: '2027-01-15',
  },
  scopes: [
    { company_id: 'own', employees: 'user@example.test', permission: 'read' },
  ],
};
(async () => {
  const browser = await chromium.launch({ args: ['--no-sandbox'] });
  try {
    for (const width of [1440, 390]) {
      const page = await browser.newPage({ viewport: { width, height: 900 } });
      page.setDefaultTimeout(5500);
      const errors = [];
      let writes = 0,
        locked = false,
        conflict = false,
        writeAccess = false;
      const form = {
        date: '2026-01-02',
        key: id,
        csrf: 'test',
        direction: [
          { value: '0', label: 'Приток', flow: 'in' },
          { value: '1', label: 'Отток', flow: 'out' },
        ],
        moneyAccount: [{ label: 'Банк', value: 'bank' }],
        cashflowCategory: [
          { value: 'sales', flow: 'in', label: 'Продажи' },
          { value: 'rent', flow: 'out', label: 'Аренда' },
        ],
        projectDirection: [],
        counterpartyId: [],
        responsibilityCenterId: [],
      };
      page.on('pageerror', (e) => errors.push(e.message));
      await page.route('**/*', async (r) => {
        const url = new URL(r.request().url());
        const path = url.pathname;
        if (path.startsWith('/build/')) return r.fulfill({ path });
        if (path === '/tabler.css') return r.fulfill({ path: '/tabler.css' });
        if (
          path.startsWith('/api/partners/cash') &&
          r.request().method() === 'POST'
        ) {
          writes++;
          return r.fulfill({
            status: 403,
            json: { error: { code: 'denied', message: 'Нет доступа' } },
          });
        }
        if (path === '/api/partners/code')
          return r.fulfill({ json: { ok: true } });
        if (path === '/api/partners/verify') {
          locked = false;
          return r.fulfill({ json: { ok: true } });
        }
        if (path === '/api/partners/update') {
          conflict = true;
          return r.fulfill({
            status: 409,
            json: { error: { code: 'changed', message: 'Изменение' } },
          });
        }
        if (path.startsWith('/api/partners/cash'))
          return r.fulfill({
            json: {
              company: 'Альфа',
              client: 'Клиент 1',
              form: writeAccess ? form : null,
              page: 1,
              more: false,
              items: [
                {
                  date: '2026-12-11',
                  account: 'Банк',
                  description: 'Оплата',
                  amount: '1190.30',
                  direction: 'OUTFLOW',
                  currency: 'RUB',
                },
              ],
            },
          });
        if (path === '/api/partners')
          return r.fulfill({
            json: {
              ...data,
              locked,
              contract: { ...data.contract, version: conflict ? 2 : 1 },
            },
          });
        if (path === '/api/partners/preview')
          return r.fulfill({
            json: {
              kind: 'client',
              email: 'team@example.test',
              expires_at: '2027-03-10',
            },
          });
        if (!path.startsWith('/partners')) return r.abort();
        const cash = path.includes('/cash/');
        const entry = entries[cash ? 'partner_cash' : 'partners'];
        const html =
          '<html lang="ru"><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><link href="/tabler.css" rel="stylesheet">' +
          entry.css
            .map((src) => '<link href="' + src + '" rel="stylesheet">')
            .join('') +
          '<body><main class="container-xl py-4"><div data-island="' +
          (cash ? 'partner-cash' : 'partners') +
          '"></div></main>' +
          entry.js
            .map((src) => '<script type="module" src="' + src + '"></script>')
            .join('') +
          '</body></html>';
        return r.fulfill({ contentType: 'text/html', body: html });
      });
      const goto = (q) => page.goto('https://local.test/partners' + q);
      async function shot(name) {
        assert.equal(
          await page.evaluate(
            () => document.documentElement.scrollWidth <= innerWidth,
          ),
          true,
          name + ' overflow ' + width,
        );
        await page.screenshot({
          path: '/shots/' + name + '-' + width + '.png',
          fullPage: true,
        });
      }
      await goto('?view=clients');
      await page.locator('summary').first().click();
      await page.getByText('Карточка клиента').first().click();
      await page.getByRole('dialog').waitFor();
      await page.keyboard.press('Escape');
      await page.getByRole('dialog').waitFor({ state: 'hidden' });
      await shot('clients');
      await goto('?view=team');
      await page.getByText('Подготовить передачу').waitFor();
      await shot('team');
      await goto('/cash/' + id + '/' + id);
      await page.getByText('Оплата').waitFor();
      await shot('cash');
      writeAccess = true;
      await page.reload();
      await page.getByText('Добавить операцию').click();
      await page.selectOption('[name=moneyAccount]', 'bank');
      await page.selectOption('[name=cashflowCategory]', 'sales');
      await page.selectOption('[name=direction]', '1');
      assert.equal(await page.inputValue('[name=cashflowCategory]'), '');
      assert.equal(
        await page
          .locator('[name=cashflowCategory] option[value=sales]')
          .count(),
        0,
      );
      await page.fill('[name=amount]', '100');
      await page.evaluate(() => {
        const form = document.querySelector('form');
        form.requestSubmit();
        form.requestSubmit();
      });
      await page.getByRole('alert').waitFor();
      assert.equal(writes, 1);
      assert.equal(await page.getByText('Оплата').count(), 0);
      locked = true;
      await goto('?view=overview');
      await page.getByText('Получить код').click();
      await page.getByText('Отправить повторно').click();
      await page.getByLabel('Код из письма').fill('123456');
      await page.getByText('Войти', { exact: true }).click();
      await page.getByText('Недавние компании').waitFor();
      {
        await goto('?view=owner');
        await page.getByText('Изменить согласие').click();
        await page
          .getByRole('dialog')
          .getByText(/Магазин · Нет доступа/)
          .waitFor();
        await page.keyboard.press('Escape');
        await shot('owner');
        await page.getByLabel('Магазин', { exact: true }).selectOption('write');
        await page.getByText('Изменить согласие').click();
        await page.getByRole('dialog').getByText('Подтвердить').click();
        await page.getByRole('alert').waitFor();
        await page.waitForFunction(
          () =>
            document.querySelector('[aria-label="Магазин"]')?.value === 'none',
        );
        assert.equal(conflict, true);
        await goto('#invite=' + 'a'.repeat(64));
        await page.getByText('Проверить код').click();
        await page.getByText(/У вас уже есть/).waitFor();
        assert.equal(new URL(page.url()).hash, '');
      }
      assert.deepEqual(errors, []);
      console.log('OK', width);
      await page.close();
    }
  } finally {
    await browser.close();
  }
})().catch((e) => {
  console.error(e.message);
  process.exitCode = 1;
});
