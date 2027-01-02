const assert = require('node:assert/strict');
const { testIsland } = require('./test-island.cjs');

const props = { types: [{ id: 'a', label: 'Тип' }], channels: [{ id: 'b', label: 'Канал' }],
  statuses: [], chargeTypes: [], costSettings: null, canFinanceWrite: true, csrfToken: 'test' };
const card = { id: 'x', number: '1', status: 'draft', recognized_at: '2026-02-01', total_amount: '100.00',
  margin: '100.00', total_direct_cost: '0.00', items: [], charges: [], adjustments: [] };
const dates = [];
function api(url, body, method) {
  if (method !== 'GET') return;
  if (url.pathname === '/api/counterparties/search' && url.searchParams.get('q') === 'Тест')
    return [{ id: 'party1', name: 'Тестовая компания', displayName: null, inn: null }];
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
  const form = { ...props, card: null, terms: null, today: '2026-02-01',
    projects: [{ id: 'p', name: 'Проект' }], members: [],
    pairs: [{ projectDirectionId: 'p', responsibilityCenterId: 'c', responsibilityCenterName: 'Центр' }] };
  await open('deal_form', 'deal-form', form);
  await page.waitForSelector('.vf-df-steps');
  assert.equal((await page.$$('.vf-df-steps li')).length, 4);
  await page.click('#party');
  await page.type('.vf-reference-window input', 'Тест');
  await clickText('Тестовая компания');
  await page.waitForSelector('#party[aria-expanded=false]');
  assert.equal(await page.$eval('#party span', el => el.innerText), 'Тестовая компания');
  await page.click('#party');
  await page.type('.vf-reference-window input', 'Тест');
  await page.waitForSelector('.vf-reference-window [aria-selected=true][value=party1]');
  await page.keyboard.press('Escape');
  await page.click('.vf-reference-window button[value=""]');
  await page.waitForFunction(() => document.querySelector('#party span')?.innerText === 'Без контрагента');
  await page.click('.vf-df-terms');
  const pick = async (id, value) => {
    await page.click('#' + id);
    await (await page.waitForSelector('.vf-reference-window button[value="' + value + '"]')).click();
  };
  await pick('projectId', 'p');
  assert.equal(await page.$eval('#centerId', el => el.value), '');
  await pick('centerId', 'c');
  assert.equal(await page.$eval('#centerId', el => el.value), 'c');
  await pick('projectId', '');
  assert.deepEqual(await page.$eval('#centerId', el => [el.value, el.disabled]), ['', true]);
  await page.waitForFunction(() => document.body.innerText.includes('ЦФО сброшен'));
  await page.evaluate(() => document.querySelector('form').requestSubmit());
  await page.waitForSelector('.vf-docform-summary:focus');

  await open('deal_form', 'deal-form', { ...form, card });
  await page.waitForSelector('.vf-df-facts');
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
  await page.waitForFunction(() => [...document.querySelectorAll('section h3')].some(el => el.innerText.startsWith('Договор №')));
  assert.equal(await page.$(contract), null);
  await clickText('Вернуться к текущим данным для изменений');
  await page.waitForSelector(contract);
  await clickText('Деньги');
  await page.waitForFunction(() => document.body.innerText.includes('Нет привязанных поступлений.'));
  assert.deepEqual(dates, [null, '2026-02-02', null]);
});
