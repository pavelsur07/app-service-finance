const assert = require('node:assert/strict');
const { testIsland } = require('./test-island.cjs');

const today = '2026-10-21';
function api(url, body, method) {
  if (method !== 'GET' || url.pathname !== '/api/cash/payment-calendar') return;
  const from = url.searchParams.get('from'), to = url.searchParams.get('to');
  const series = {};
  for (let d = Date.parse(from); d <= Date.parse(to); d += 86400000) {
    series[new Date(d).toISOString().slice(0, 10)] = '1000.00';
  }
  const plans = ['A', 'B'].map(id => ({
    id, day: from, date: from, currency: 'RUB', amount: '100.00', article: 'Аренда', category: 'rent',
    account: 'a', type: 'OUTFLOW', status: 'PLANNED', party: id, counterparty: null, comment: null,
    frozen: false, matched: false, series: null, version: 1,
  }));
  return {
    today, plans, series, outside: [], accounts: { a: 'Счёт' }, currency: 'RUB', currencies: ['RUB'],
    rates: {}, accountCurrencies: { a: 'RUB' }, currencyGaps: { RUB: null }, excluded: [], fxDifference: '0',
    current: '1000', opening: '1200', closing: '1000', inflow: '0', outflow: '200', adjustment: '0',
    gap: null, accountGaps: { a: null }, accountSeries: { a: series }, flows: {},
  };
}

testIsland(api, async ({ page, open }) => {
  await open('cash_calendar_page', 'cash-calendar', { today, categories: [], canWrite: true, csrfToken: 'test' },
    '?scale=week&rows=accounts&currency=RUB');
  const stack = '.vf-cal-chip.is-stack';
  await page.waitForSelector(stack);
  assert.equal((await page.$$('.vf-cal-head[data-from]')).length, 8);
  await page.click(stack);
  await page.waitForSelector('.vf-cal-panel .vf-cal-li');
  assert.equal((await page.$$('.vf-cal-panel .vf-cal-li')).length, 2);
  await page.click('.vf-cal-panel .vf-cal-li');
  await page.waitForFunction(() => document.querySelector('.vf-cal-panel')?.innerText.includes('Согласовать'));
  await page.keyboard.press('Escape');
  await page.waitForSelector('.vf-cal-panel', { hidden: true });
  await page.click('.vf-cal-hint input');
  assert.equal((await page.$$('.vf-cal-chip')).length, 2);
  await page.waitForSelector('.vf-cal-row--acc', { visible: true });
  await page.click('.vf-cal-toggle');
  await page.waitForSelector('.vf-cal-row--acc', { hidden: true });
  await page.click('.vf-cal-toggle');
  await page.waitForSelector('.vf-cal-row--acc', { visible: true });
  await page.setViewport({ width: 390, height: 844 });
  await page.waitForSelector('.vf-cal-days .vf-cal-li', { visible: true });
  assert.equal((await page.$$('.vf-cal-days section')).length, 56);
  assert.equal((await page.$$('.vf-cal-days .vf-cal-li')).length, 2);
});
