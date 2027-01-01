const assert = require('node:assert/strict');
const { testIsland } = require('./test-island.cjs');

const months = Array.from({ length: 12 }, (_, i) => '2026-' + String(i + 1).padStart(2, '0'));
const pair = { projectDirectionId: 'p', responsibilityCenterId: 'c', projectName: 'Проект', centerName: 'ЦФО', label: 'Пара', system: false };
const props = {
  page: 'version', versionId: 'v', year: 2026, editable: true, canWrite: true, pairs: [pair], csrfToken: 'test',
  version: { id: 'v', year: 2026, name: 'План', status: 'draft', statusLabel: 'Черновик' },
  gridUrl: '/grid', cellsUrl: '/cells', fillUrl: '/fill', exportUrl: '/export',
};
const row = { id: 'a', level: 2, name: 'Продажи', type: 'LEAF_INPUT', editable: true, flow: 'income', format: 'MONEY',
  rule: null, code: null, values: { [months[0]]: '100.00' }, comments: {}, total: '100.00' };
const rows = [{ ...row, values: { ...row.values }, level: 1, name: 'Группа', id: 'group', type: 'SUBTOTAL', editable: false }, row];
const saves = [], fills = [];
function api(url, body) {
  if (url.pathname === '/grid') return { versionId: 'v', year: 2026, months, rows, warnings: [] };
  if (url.pathname === '/cells') {
    saves.push(body.cells);
    if (saves.length === 1) return { status: 500, error: 'Ошибка записи' };
    for (const cell of body.cells) row.values[cell.month] = cell.amount;
    return { saved: body.cells.length };
  }
  if (url.pathname === '/fill') {
    fills.push(body);
    return { changed: 1, skipped: 0, overwrite: 1, applied: body.apply,
      cells: [{ plCategoryId: 'a', month: months[0], amount: '300.00', previous: row.values[months[0]] }] };
  }
}
testIsland(api, async ({ page, open, clickText }) => {
  await open('budget_page', 'budget-page', props);
  const cell = '[data-report-scroll] tbody tr:nth-child(2) td:nth-child(2)';
  const toggle = '.report-toggle';
  await page.waitForSelector(cell);
  await page.click(cell);
  await page.keyboard.press('F2');
  await page.keyboard.type('999');
  await page.keyboard.press('Escape');
  await page.keyboard.press('Enter');
  assert.equal(await page.$eval(cell + ' input', el => Number(el.value)), 100);
  await page.keyboard.type('123');
  await page.keyboard.press('Tab');
  await page.keyboard.press('Enter');
  await page.waitForSelector('tbody td:nth-child(3) input');
  await page.keyboard.press('Escape');
  await page.waitForSelector('[data-budget-save="failed"]');
  await page.click('.budget-save__retry');
  await page.waitForSelector('[data-budget-save="saved"]');
  assert.deepEqual(saves[0], [{ plCategoryId: 'a', month: months[0], projectDirectionId: 'p', responsibilityCenterId: 'c', amount: '123.00', comment: null }]);
  assert.deepEqual(saves[1], saves[0]);
  await page.click(cell);
  const pasted = page.waitForResponse(response => response.url().endsWith('/cells'));
  await page.evaluate(() => {
    const clipboardData = new DataTransfer();
    clipboardData.setData('text/plain', '200\t250');
    document.querySelector('[data-report-scroll]').dispatchEvent(new ClipboardEvent('paste', { clipboardData, bubbles: true }));
  });
  await page.waitForSelector('[data-budget-paste-message]');
  await pasted;
  await page.waitForSelector('[data-budget-save="saved"]');
  assert.deepEqual(saves[2].map(c => [c.month, c.amount]), [[months[0], '200.00'], [months[1], '250.00']]);
  await page.click(toggle);
  await page.waitForSelector(cell, { hidden: true });
  await page.reload();
  await page.waitForSelector(toggle + '[aria-expanded=false]');
  assert.equal(await page.$(cell), null);
  await page.click(toggle);
  await page.waitForSelector(cell);
  await page.click('[data-budget-dropdown=helpers] button');
  await page.click('[data-budget-helper=last_year_fact]');
  await clickText('Показать изменения');
  await page.waitForSelector('[data-budget-fill-cell=overwrite]');
  assert.equal(fills[0].apply, false);
  assert.deepEqual(fills[0].categoryIds, ['a']);
  await page.click('[data-budget-fill-apply]');
  await page.waitForSelector('[data-budget-fill-message]');
  assert.deepEqual(fills[1], { ...fills[0], apply: true, confirmOverwrite: true });
});
