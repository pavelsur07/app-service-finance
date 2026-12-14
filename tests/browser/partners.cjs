const { chromium } = require('/workspace/apps/admin/node_modules/playwright');
const fs = require('fs');
const digest = require('node:crypto')
  .createHash('sha256')
  .update('a'.repeat(64))
  .digest('hex');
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
  participant: true,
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
  proposals: [
    {
      id: 'waiting',
      email: 'new@example.test',
      readers: 1,
      writers: 0,
      until: null,
      expires_at: '2027-01-15',
    },
  ],
  inbox: [],
  outgoing: null,
  verified: true,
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
      let connect = false,
        incoming = false,
        outgoing = null,
        last;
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
        if (
          [
            '/api/partners/propose',
            '/api/partners/invite',
            '/api/partners/approve',
            '/api/partners/acceptInbox',
          ].includes(path)
        ) {
          last = r.request().postDataJSON();
          if (last.operation === 'propose')
            outgoing = { ...data.proposals[0], email: last.email };
          return r.fulfill({ json: { ok: true, sent: true } });
        }
        if (path === '/api/partners')
          return r.fulfill({
            json: {
              ...data,
              locked,
              outgoing,
              inbox: incoming
                ? [
                    {
                      email: 'sender@example.test',
                      kind: 'client',
                      digest,
                      expires_at: '2027-01-15',
                    },
                  ]
                : [],
              contract: connect
                ? null
                : { ...data.contract, version: conflict ? 2 : 1 },
            },
          });
        if (path === '/api/partners/select') {
          last = r.request().postDataJSON();
          return r.fulfill({
            json: { url: '/partners/cash/' + id + '/' + id },
          });
        }
        if (path === '/partners/switch') {
          return r.fulfill({
            contentType: 'text/html',
            body:
              `<html lang="ru"><meta charset="UTF-8"><div data-island="partner-switcher" data-csrf="test"
            data-clients='[{"scope":"grant","company":"client","name":"Альфа","client":"Клиент 1"}]'>
            <form action="/own"><select><option value="own">Своя</option><option value="two">Магазин</option></select></form></div>` +
              entries.partner_switcher.js
                .map(
                  (src) => '<script type="module" src="' + src + '"></script>',
                )
                .join(''),
          });
        }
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
      await page.getByText('Заявки от клиентов').waitFor();
      await shot('requests');
      await page.getByText('Добавить клиента', { exact: true }).click();
      await page.getByLabel('Email клиента').fill('client@example.test');
      await page.getByText('Отправить приглашение', { exact: true }).click();
      await page.getByRole('status').waitFor();
      assert.equal(last.kind, 'client');
      assert.equal(last.send, true);
      await page.getByText('Принять клиента', { exact: true }).click();
      await page
        .getByRole('dialog')
        .getByText('Подтвердить', { exact: true })
        .click();
      await page.getByRole('dialog').waitFor({ state: 'hidden' });
      assert.equal(last.id, 'waiting');
      await page.locator('summary').first().click();
      await page.getByText('Карточка клиента').first().click();
      await page.getByRole('dialog').waitFor();
      await page.keyboard.press('Escape');
      await page.getByRole('dialog').waitFor({ state: 'hidden' });
      await shot('clients');
      await goto('?view=team');
      await page.getByText('Подготовить передачу').waitFor();
      await shot('team');
      await goto('/switch');
      const picker = page.getByLabel('Переключить компанию');
      await picker.waitFor();
      assert.equal(await picker.locator('optgroup').count(), 2);
      await picker.selectOption('grant');
      await page.getByText('Компания клиента', { exact: true }).waitFor();
      assert.deepEqual(last, {
        operation: 'select',
        company: 'client',
        scope: 'grant',
      });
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
      await Promise.all([
        page.waitForEvent('load'),
        page.getByText('Войти', { exact: true }).click(),
      ]);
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
        await page
          .getByRole('dialog')
          .getByText('Подтвердить', { exact: true })
          .click();
        await page.getByRole('alert').waitFor();
        await page.waitForFunction(
          () =>
            document.querySelector('[aria-label="Магазин"]')?.value === 'none',
        );
        assert.equal(conflict, true);
        connect = true;
        await goto('?view=owner');
        await page.getByText('Подключить аутсорсера', { exact: true }).click();
        await page.getByLabel('Email аутсорсера').fill('bureau@example.test');
        await page
          .getByLabel('Своя фирма', { exact: true })
          .selectOption('read');
        assert.equal(await page.getByText(/user@example.test/).count(), 0);
        await shot('propose');
        await page.getByText('Отправить заявку', { exact: true }).click();
        await page
          .getByRole('dialog')
          .getByText('Подтвердить', { exact: true })
          .click();
        await page.getByText('Отменить заявку', { exact: true }).waitFor();
        assert.equal(last.email, 'bureau@example.test');
        assert.equal(last.permissions.own, 'read');
        assert.equal(last.permissions.two, 'none');
        incoming = true;
        outgoing = null;
        await goto('#invite=' + 'b'.repeat(64));
        await page.getByText(/Приглашение не найдено/).waitFor();
        await goto('#invite=' + 'a'.repeat(64));
        await page.getByText('Приглашение по ссылке').waitFor();
        await page.getByText('Выбрать компании', { exact: true }).click();
        await page.getByLabel('Магазин', { exact: true }).selectOption('write');
        await page.getByText('Подтвердить доступ', { exact: true }).click();
        await page
          .getByRole('dialog')
          .getByText('Подтвердить', { exact: true })
          .click();
        await page.getByRole('dialog').waitFor({ state: 'hidden' });
        assert.equal(last.operation, 'acceptInbox');
        assert.equal(last.digest, digest);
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
