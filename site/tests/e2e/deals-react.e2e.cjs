const assert = require('node:assert/strict');
const { testIsland } = require('./test-island.cjs');

const props = { types: [{ id: 'a', label: 'Тип' }], channels: [{ id: 'b', label: 'Канал' }],
  statuses: [], chargeTypes: [], costSettings: null, canFinanceWrite: true, csrfToken: 'test' };
const card = { id: 'x', number: '1', status: 'draft', recognized_at: '2026-02-01', total_amount: '100.00',
  margin: '100.00', total_direct_cost: '0.00', items: [], charges: [], adjustments: [] };
const dates = [];
function api(url, body, method) {
  if (method !== 'GET') return;
  if (url.pathname === '/api/deals/x') return card;
  if (url.pathname !== '/api/deals/x/financials') return;
  dates.push(url.searchParams.get('asOf'));
  return {
    summary: { gross: '100.00', unrealized: '100.00', received: '0.00', unallocated: '0.00', refund_due: '0.00', adjustment: '0.00' },
    terms: null, choices: { members: [], projects: [], pairs: [], receipts: [] },
    sales: [], corrections: [], payments: [], refunds: [], amendments: [], schedule: [], allocations: [],
  };
}

testIsland(api, async ({ page, open, clickText }) => {
  await open('deal_form', 'deal-form', { ...props, card: null, terms: null, today: '2026-02-01',
    projects: [{ id: 'p', name: 'Проект' }], members: [],
    pairs: [{ projectDirectionId: 'p', responsibilityCenterId: 'c', responsibilityCenterName: 'Центр' }] });
  await page.waitForSelector('.vf-df-steps');
  assert.equal((await page.$$('.vf-df-steps li')).length, 4);
  await page.click('.vf-df-terms');
  await page.select('#projectId', 'p');
  await page.select('#centerId', 'c');
  assert.equal(await page.$eval('#centerId', el => el.value), 'c');
  await page.select('#projectId', '');
  assert.deepEqual(await page.$eval('#centerId', el => [el.value, el.disabled]), ['', true]);
  await page.evaluate(() => document.querySelector('form').requestSubmit());
  await page.waitForSelector('.vf-docform-summary:focus');

  await open('deal_card_page', 'deal-card', { ...props, dealId: 'x', canWrite: true, canFinanceRead: true }, '?section=contract');
  const contract = 'input[name=contractNumber]';
  await page.waitForSelector(contract);
  await clickText('Экономика');
  await page.$eval('section input[type=date]', el => {
    Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value').set.call(el, '2026-02-02');
    el.dispatchEvent(new Event('input', { bubbles: true }));
  });
  await clickText('Договор');
  await page.waitForSelector('section [role=status]', { hidden: true });
  assert.equal(await page.$(contract), null);
  await clickText('Вернуться к текущим данным для изменений');
  await page.waitForSelector(contract);
  assert.deepEqual(dates, [null, '2026-02-02', null]);
});
