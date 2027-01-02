const assert = require('node:assert/strict');
const { testIsland } = require('./test-island.cjs');

const projects = [
  { id: 'group', name: 'Группа', level: 1, selectable: false },
  { id: 'leaf', name: 'Точка', level: 2, selectable: true },
  { id: 'general', name: 'Общие суммы', level: 1, selectable: true },
  { id: 'other', name: 'Филиал', level: 2, selectable: true },
];

testIsland(() => undefined, async ({ page, open, clickText }) => {
  page.on('dialog', dialog => dialog.accept());
  const selectGeneral = async selector => {
    const field = await page.waitForSelector(selector);
    assert.equal(await field.evaluate(el => el.value), '');
    await field.click();
    const group = await page.waitForSelector('.vf-reference-window button[value="group"][data-selectable="false"]');
    if (await group.evaluate(el => el.getAttribute('aria-expanded') === 'true')) {
      await group.click();
      await page.waitForSelector('.vf-reference-window button[value="leaf"]', { hidden: true });
    }
    await group.click();
    await page.waitForSelector('.vf-reference-window button[value="leaf"]');
    assert.equal(await field.evaluate(el => el.value), '');
    await page.click('.vf-reference-window button[value="general"][data-selectable="true"]');
    await page.waitForSelector('.vf-reference-window', { hidden: true });
    assert.equal(await page.$eval(selector, el => el.value), 'general');
  };
  await open('deal_form', 'deal-form', {
    types: [], channels: [], statuses: [], chargeTypes: [], costSettings: null, canFinanceWrite: true,
    card: null, terms: null, today: '2027-01-01', projects, members: [], pairs: [],
  });
  await (await page.waitForSelector('.vf-df-terms')).click();
  await selectGeneral('#projectId');

  const employee = { id: 'e', name: 'Иван', fixed: '100', bonus: '0', shares: { group: '100' }, bonuses: {}, center: '', category: '' };
  const payroll = { month: '2027-01', employees: [employee], newId: 'n', history: [], previous: [],
    sheet: { lines: [], version: 0, document: null, summary: {} },
    choices: { projectTree: projects, projects: Object.fromEntries(projects.map(p => [p.id, p.name])), centers: {}, pairs: {}, categories: {} } };
  await open('payroll_page', 'payroll', { ...payroll, staffTab: true });
  await clickText('Добавить сотрудника');
  await selectGeneral('button[aria-label="Проект 1"]');
  await open('payroll_page', 'payroll', { ...payroll, staffTab: false });
  await clickText('Заполнить по сотрудникам');
  await page.waitForSelector('tr [role="alert"]');
  await page.click('tr button.btn-link');
  await page.waitForSelector('button[aria-label="Проект 1"][value="group"]');
});
