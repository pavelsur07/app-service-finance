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
    terms: { version: 2, project_id: 'p' }, choices: { members: [], categories: [], projects: [
      { id: 'group', name: 'Группа', level: 1, selectable: false },
      { id: 'p', name: 'Проект', level: 2, selectable: true },
    ], pairs: [{ projectDirectionId: 'p', responsibilityCenterId: 'c', responsibilityCenterName: 'Центр' }],
      receipts: ['r1', 'r2'].map(id => ({ id, occurred_at: '2026-02-01', amount: '100.00', available: '100.00' })),
      paymentTargets: [{ id: 'x', number: '1' }] },
    sales: [], corrections: [], payments: [], refunds: [], amendments: card.status === 'confirmed' ? [
      { signed_at: '2026-03-01', previous: { terms: { project_id: 'group' } }, current: {} },
    ] : [], schedule: [], allocations: [],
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

  const categories = ['base', 'custom'].map(id => ({ id, name: id, flow: 'EXPENSE' }));
  await open('deal_form', 'deal-form', { ...form,
    card: { ...card, charges: [{ id: 'row', charge_type_id: 't1', amount: '10.00',
      recognized_at: card.recognized_at, expenseCategoryId: 'custom' }] },
    chargeTypes: ['t1', 't2'].map(id => ({ id, name: id, kind: 'goods', is_active: true })),
    costSettings: { categories, expenseMappings: { t1: 'custom', t2: 'base' } },
  });
  const chooseType = async id => {
    await (await page.waitForSelector('button[aria-label="Тип расхода 1"]')).click();
    await (await page.waitForSelector('.vf-reference-window button[value="' + id + '"]')).click();
    return page.$eval('button[aria-label="Статья ОПиУ 1"]', el => el.value);
  };
  const sameType = await chooseType('t1');
  await page.click('button[aria-label="Статья ОПиУ 1"]');
  await (await page.waitForSelector('.vf-reference-window button[value="custom"]')).click();
  await page.waitForSelector('.vf-reference-window', { hidden: true });
  assert.ok(await page.$('.vf-dc-over'), 'Повторный выбор не снимает ручную статью');
  page.once('dialog', dialog => dialog.accept());
  assert.equal(await chooseType('t2'), 'base');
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

  card.status = 'confirmed';
  await open('deal_card_page', 'deal-card', { ...props, dealId: 'x', canWrite: true, canFinanceRead: true }, '?section=contract');
  await clickText('Деньги');
  await page.waitForSelector('#deal-receipt');
  await pick('deal-receipt', 'r1');
  const advance = 'input[name="advances.x"]';
  await page.type(advance, '25');
  await pick('deal-receipt', 'r1');
  const samePayment = await page.$eval(advance, el => el.value);
  await pick('deal-receipt', 'r2');
  assert.equal(await page.$eval(advance, el => el.value), '');
  assert.deepEqual([sameType, samePayment], ['custom', '25']);
  await clickText('Признание');
  await page.waitForSelector('input[name=recognizedAt]');
  assert.equal(await page.$eval('#projectId', el => el.value), '');
  await pick('projectId', 'p');
  await pick('centerId', 'c');
  assert.deepEqual(await page.$eval('input[name=recognizedAt]', el => {
    const data = new FormData(el.form);
    return [data.get('projectId'), data.get('centerId')];
  }), ['p', 'c']);
  await page.$eval('input[name=recognizedAt]', el => {
    Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value').set.call(el, '2026-03-01');
    el.dispatchEvent(new Event('input', { bubbles: true }));
  });
  await page.waitForSelector('#projectId', { hidden: true });
});
