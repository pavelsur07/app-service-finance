const assert = require('node:assert/strict');
const { testIsland } = require('./test-island.cjs');
const { chooseAccount } = require('./reference-picker.cjs');

const props = {id:'operation', csrfToken:'test', canWrite:true};
const day = '2026-10-15';
const accounts = ['RUB','USD','RUB'].map((currency,i) => ({id:'a'+i,name:'Счёт '+i,balance:'55.00',currency}));
const side = {id:props.id,occurred_at:day,amount:'100.00',document:null};
const card = {...side,account:accounts[0],source:{label:'Банк'},currency:'RUB',description:'Оплата',
  direction:'INFLOW',counterparty:{id:'p',name:'Клиент'},responsibility_center:null,splits:[],documents:[],
  deleted_at:null, transfer_id:null, is_transfer:false, actions:{edit:true,delete:true,create_document:{allowed:false,reason:'Сначала выберите статью'}}};
function api(url) {
  switch(url.pathname) {
    case '/api/cash/transfers/form': return {default_date:day,accounts};
    case '/api/cash/transactions/operation': return card;
    case '/api/cash/transactions/operation/refunds': return {visible:true,links:[],can_link:false};
    case '/api/cash/transactions/form': return {categories:[{id:'one',name:'Продажи',parent_id:null,flow:'in'}]};
    case '/api/cash/transactions/operation/refund-pl': return {original:side,refund:side,currency:'RUB',direction:'OUTFLOW',can_decide:true,
      decision:null,different_analytics:true,choices:['reverse','keep','exclude','balance','reset'].map(choice=>({choice,profit_change:'55.00'}))};
  }
}
testIsland(api, async ({page,open,clickText}) => {
  page.on('dialog', dialog => dialog.accept());
  const operation = screen => open('cash_operation_pages','cash-operation-pages',props,'',screen);
  const body = () => page.evaluate(() => document.body.innerText);
  async function fits(selector) {
    await page.waitForSelector(selector);
    for (const width of [1920,1280,1024,768,390]) {
      await page.setViewport({width,height:820});
      assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth <= innerWidth),selector+' '+width);
    }
  }
  for(const state of ['partial','none','full','over']) {
    card.pnl = {state,allocated:'45.00',unallocated:'55.00'};
    await operation('show');
    await fits('#dds-op-docs-title');
    for (const text of ['Сначала выберите статью','Что ещё можно','Создать правило','История','Учесть оплату']) assert.ok((await body()).includes(text),text);
  }
  card.is_transfer = true;
  card.transfer_id = 'transfer';
  await operation('show');
  await fits('#dds-op-details-title');
  assert.equal(await page.$('#dds-op-docs-title, #refunds'),null);
  card.is_transfer = false;
  card.transfer_id = null;
  await operation('splits');
  await fits('.dds-splits');
  await clickText('Добавить строку');
  await page.click('button[aria-label^="Статья, строка 2"]');
  await page.waitForSelector('.vf-reference-window');
  await page.keyboard.press('Escape');
  await operation('refund-pl');
  await fits('.vf-cx-pick');
  assert.equal(await page.$$eval('.vf-cx-pick button',items=>items.length),5);
  assert.ok(await page.$('#refund-pl button.btn-primary:disabled'));
  await page.click('.vf-cx-pick button');
  assert.ok(await page.$('#refund-pl button.btn-primary:enabled'));
  await open('cash_transfer_pages','cash-transfer-pages',props,'','new');
  const field = name => '#cash-transfer-'+name;
  await fits(field('sourceAccount'));
  await chooseAccount(page,field('sourceAccount'),'a0');
  await chooseAccount(page,field('targetAccount'),'a2');
  await page.type(field('sourceAmount'),'100');
  assert.ok((await body()).includes('не хватает'));
  assert.equal(await page.$(field('targetAmount')),null);
  await chooseAccount(page,field('targetAccount'),'a1');
  await page.type(field('targetAmount'),'1');
  await page.click('button[aria-label="Поменять местами"]');
  assert.equal(await page.$eval(field('sourceAccount'),el=>el.value),'a1');
  await fits(field('sourceAccount'));
});
