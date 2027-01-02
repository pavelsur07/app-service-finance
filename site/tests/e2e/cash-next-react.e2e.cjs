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
const categories = [{id:'one',name:'Продажи',parentId:null,level:1,flow:'in'}];
const row = { ...side, version:'v',kind:'queue',direction:'INFLOW',currency:'RUB',description:'Платёж',counterparty:null,
  category:'Продажи',source:'Вручную',reasons:[],suggestions:[],verdict:null,ai_category:null };
const review = {month:'2026-10', months:[{key:'2026-10',label:'октябрь'}], closed:false,items:[row],total:1,page:1,limit:50,
  counts:{queue:{total:1,pending:1},sample:{total:0,pending:0}},groups:[],materiality:{source:'top',threshold:null,top_size:10},
  ai_check:{refusal:null,checked:0,disagreed:0},totals:[],accuracy:[],history:[]};
const queue = {company_id:'own',page:1,limit:50,total:1,groups:[],rows:[{...row,status:'unassigned',account:accounts[0],open_amount:'100.00',group:'g'}],
  summary:{statuses:[{status:'unassigned',count:1,totals:[]}],open_count:1,conflicts:0,processing:0,open_from:null}};
const leg = (i) => ({transaction_id:'leg'+i,account:accounts[i],amount:'100.00',currency:'RUB',category:[]});
const transfer = {id:props.id,occurred_at:day,version:'v',description:'Перевод',rate:null,source:leg(0),target:leg(2),
  actions:{edit:true,delete:true,restore:false},deleted_at:null,edit_blocked_reason:null};
const refunds = {visible:true,links:[],can_link:true,currency:'RUB',amount:'100.00',candidates:[{...side,id:'original',available:'100.00',account:'Банк'}]};
let emptyDeleted=false;
let runReads=0, failNext=false;
const run = {id:'run',filter:{from:day,to:day,accounts:[],rules:[],mode:'safe'},pending:4,counts:[],reasons:[],totals_by_reason:[],
  totals:[{direction:'INFLOW',currency:'RUB',amount:'100.00',count:1}],items:[],total:0,confirmed_at:null,can_confirm:true,dispatch_failed:false};
function api(url, payload, method) {
  if(method==='PUT') return {status:409,error:{code:'cash_transfer_changed',message:'Версия изменилась'}};
  if(method==='POST') return {status:422,error:{code:'domain_rule_violated',message:'Период закрыт'}};
  const deleted = {...side, deleted_at:day+'T12:00:00+03:00',deleted_by:'author@example.test', source:accounts[0],target:accounts[1],
    account:'Банк',categories:[],direction:'INFLOW',currency:'RUB',transfer_id:null};
  if(url.searchParams.get('actor')==='foreign') return {status:404,error:{code:'not_found',message:'Нет автора'}};
  if(url.searchParams.get('from')==='invalid') return {status:422,error:{code:'validation_failed',message:'Неверная дата'}};
  switch(url.pathname) {
    case '/api/cash/auto-rule-runs': return {items:[{id:'run',confirmed_at:day+'T12:00:00+03:00'}]};
    case '/api/cash/auto-rule-runs/run': runReads++;
      if (failNext) {
        failNext=false;
        return { status:500, error:{code:'server',message:'Ошибка сервера'} };
      }
      return run;
    case '/api/cash/transactions/audit': return {actors:[{id:'owner',email:'author@example.test'}],page:1,total:2,limit:50,
      items:[null,{date:day,label:'Продажи',amount:'-1000.00',currency:'RUB'}].map((operation,i)=>({id:String(i),created_at:deleted.deleted_at,
        action:'UPDATE',actor:'author@example.test',transaction_id:side.id,operation,diff:{description:['до','после']}}))};
    case '/api/cash/transactions/deleted':
    case '/api/cash/transfers/deleted': return emptyDeleted ? {total:0,items:[],page:1,limit:50} : {items:[{...deleted,source:{account:'Банк',amount:'100.00',currency:'RUB'},target:{account:'Касса',amount:'100.00',currency:'RUB'}}],total:1,page:1,limit:50};
    case '/api/cash/category-review': return review;
    case '/api/cash/assignment-queue': return queue;
    case '/api/cash/assignment-batches/last': return {batch:null};
    case '/api/cash/transfers/operation': return transfer;
    case '/api/cash/transfers/form': return {default_date:day,accounts};
    case '/api/cash/transactions/operation': return card;
    case '/api/cash/transactions/operation/refunds': return refunds;
    case '/api/cash/transactions/form': return {categories:[{id:'one',name:'Продажи',parent_id:null,flow:'in'}]};
    case '/api/cash/transactions/operation/refund-pl': return {original:side,refund:side,currency:'RUB',direction:'OUTFLOW',can_decide:true,
      decision:null,different_analytics:true,choices:['reverse','keep','exclude','balance','reset'].map(choice=>({choice,profit_change:'55.00'}))};
  }
}
testIsland(api, async ({page,open,clickText}) => {
  page.on('dialog', dialog => dialog.accept());
  const pages = (screen, search='') => open('cash_operations_pages','cash-operations-pages',{...props,categories,accounts,rules:[],defaultPeriod:{from:day,to:day}},search,screen);
  const operation = screen => open('cash_operation_pages','cash-operation-pages',props,'',screen);
  const body = () => page.evaluate(() => document.body.innerText);
  async function fits(selector) {
    await page.waitForSelector(selector);
    for (const width of [1920,1280,1024,768,390]) {
      await page.setViewport({width,height:820});
      assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth <= innerWidth),selector+' '+width);
    }
  }
  for(const query of ['?actor=foreign','?from=invalid']) {
    await pages('audit',query);
    const link=await page.waitForSelector('[role=alert] a');
    assert.equal(await link.evaluate(a=>a.getAttribute('href')),'/cash/transactions/audit');
  }
  for(const state of ['partial','none','full','over']) {
    card.pnl = {state,allocated:'45.00',unallocated:'55.00'};
    await operation('show');
    await fits('#dds-op-docs-title');
    for (const text of ['Сначала выберите статью','Что ещё можно','Создать правило','История','Учесть оплату']) assert.ok((await body()).includes(text),text);
  }
  const waitText = text=>page.waitForFunction(t=>document.body.innerText.includes(t),{},text);
  await waitText('Подтвердить возврат');
  refunds.links = [{...side,refund_id:'r',original_id:'o',decision:null,can_review:true}];
  await operation('show');
  await waitText('Как учесть в ОПиУ');
  card.direction = 'OUTFLOW';
  card.splits = ['Статья 1','Статья 2'].map(label=>({path:[label],amount:'50.00'}));
  await operation('show');
  await waitText('Изменить разбивку');
  await clickText('Удалить');
  await page.waitForSelector('[role=dialog]');
  await page.keyboard.press('Escape');
  card.deleted_at=day+'T12:00:00+03:00';
  await operation('show');
  await waitText('Удалена');
  card.deleted_at=null;
  card.splits=[];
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
  await page.focus('button[aria-label^="Статья, строка 2"]');
  await page.keyboard.press('Enter');
  await page.waitForSelector('.vf-reference-window');
  await page.keyboard.press('Escape');
  await operation('refund-pl');
  await fits('.vf-cx-pick');
  assert.equal(await page.$$eval('.vf-cx-pick button',items=>items.length),5);
  assert.ok(await page.$('#refund-pl button.btn-primary:disabled'));
  await page.focus('.vf-cx-pick button');
  await page.keyboard.press('Tab');
  await page.keyboard.press('Enter');
  assert.ok(await page.$('#refund-pl button.btn-primary:enabled'));
  await open('cash_transfer_pages','cash-transfer-pages',props,'','new');
  const field = name => '#cash-transfer-'+name;
  await fits(field('sourceAccount'));
  await clickText('Создать перевод');
  await page.waitForSelector('.dds-op__summary');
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
  const showTransfer = screen=>open('cash_transfer_pages','cash-transfer-pages',props,'',screen);
  await showTransfer('edit');
  await page.waitForSelector(field('description'));
  await page.type(field('description'),'x');
  await clickText('Сохранить перевод');
  await waitText('Открыть новую версию');
  assert.ok(await page.$('.dds-op__save:disabled'));
  assert.ok(await page.$eval(field('description'),el=>el.value.includes('x')));
  transfer.version='v2';
  await clickText('Открыть новую версию');
  await page.waitForFunction(()=>document.querySelector('#cash-transfer-description')?.value==='Перевод');
  await showTransfer('show');
  await fits('.dds-info');
  await clickText('Удалить перевод');
  await page.waitForSelector('[role=dialog]');
  await page.keyboard.press('Escape');
  transfer.actions.edit=false;
  transfer.edit_blocked_reason='Период закрыт';
  await showTransfer('show');
  await waitText('Период закрыт');
  transfer.deleted_at=day+'T12:00:00+03:00';
  transfer.actions={restore:true};
  await showTransfer('show');
  await waitText('Восстановить перевод');
  await pages('review');
  await fits('.vf-review-close');
  assert.ok(await page.$('.vf-review-close:disabled'));
  assert.ok((await body()).includes('Осталось решить 1'));
  await page.setViewport({width:1280,height:820});
  assert.equal(await page.$eval('.vf-review-decision .vf-reference-cell button',el=>el.offsetWidth),400);
  await page.click('.vf-review-decision .vf-reference-cell button');
  await page.waitForSelector('.vf-reference-window');
  assert.ok(await page.$eval('.vf-reference-window',el=>{
    const rect=el.getBoundingClientRect();
    return rect.width===400 && rect.left>=0 && rect.top>=0 && rect.bottom<=innerHeight && rect.right<=innerWidth;
  }));
  await page.keyboard.press('Escape');
  review.items=[];
  review.counts.queue.pending=0;
  review.total=0;
  await pages('review');
  await waitText('Всё решено');
  review.closed=true;
  await pages('review');
  await waitText('Закрытые проверки');
  await open('cash_assignment_page','cash-assignment',{...props,companyId:'own',categories,accounts,recentCategoryIds:['one']},'?view=rows');
  await fits('input[aria-label^="Выбрать операцию"]');
  await page.click('input[aria-label^="Выбрать операцию"]');
  await clickText('Выбрать статью');
  await page.waitForSelector('[role=dialog] [data-reference-list]');
  await page.keyboard.press('Escape');
  await page.setViewport({width:1280,height:820});
  await page.waitForSelector('aside [data-reference-list]',{visible:true});
  await page.type('aside input:not([type=checkbox])','Нет совпадения');
  await page.waitForSelector('aside [role=option]',{hidden:true});
  queue.summary={...queue.summary,open_count:0,statuses:[{status:'assigned',count:1}]};
  queue.total=0;
  queue.rows=[];
  await open('cash_assignment_page','cash-assignment',{...props,companyId:'own',categories,accounts,recentCategoryIds:[]});
  await waitText('Все операции разнесены');
  assert.equal(await page.$('aside'),null);
  await pages('audit','?action=UPDATE&page=3');
  await fits('.vf-cx-log');
  assert.equal(await page.$$eval('.vf-cx-log tbody a',a=>a.length),1);
  await page.type('input[name=q]','1000');
  await chooseAccount(page,'button[aria-label="Автор"]','owner');
  await clickText('Применить');
  await page.waitForFunction(()=>location.search.includes('actor=owner'));
  assert.ok(page.url().includes('q=1000') && page.url().includes('action=UPDATE') && !page.url().includes('page=3'));
  await pages('deleted');
  await fits('.vf-cx-log');
  assert.ok((await body()).includes('author@example.test'));
  await clickText('Восстановить');
  await waitText('Период закрыт');
  assert.ok(await page.$('.vf-cx-log tbody tr'));
  await open('cash_transfer_pages','cash-transfer-pages',props,'','deleted');
  await fits('.vf-cx-log');
  assert.ok((await body()).includes('author@example.test'));
  emptyDeleted=true;
  await pages('deleted');
  await waitText('Нет удалённых операций');
  await pages('auto-rule-apply');
  await fits('[data-rule-run-preview]');
  const result = () => pages('auto-rule-apply','?run=run');
  await result();
  await fits('[data-rule-run-results]');
  assert.ok(await page.$('[data-rule-run-confirm] button:enabled'));
  run.filter.mode='replace_auto_assigned';
  await result();
  await fits('[data-rule-run-confirm]');
  assert.ok(await page.$('[data-rule-run-confirm] button:disabled'));
  await page.click('[data-rule-run-confirm] input');
  assert.ok(await page.$('[data-rule-run-confirm] button:enabled'));
  run.confirmed_at=day+'T12:00:00+03:00';
  await result();
  await waitText('Ожидают применения');
  assert.equal(await page.$('[data-rule-run-confirm]'),null);
  const previous = runReads;
  const visible = hidden=>page.evaluate(h=>{
    Object.defineProperty(document,'hidden',{value:h,configurable:true});
    document.dispatchEvent(new Event('visibilitychange'));
  },hidden);
  await visible(true);
  await new Promise(resolve=>setTimeout(resolve,3500));
  assert.equal(runReads,previous);
  await page.focus('[data-rule-run-results] a');
  failNext=true;
  run.dispatch_failed=true;
  await visible(false);
  await waitText('Повторить отправку ожидающих');
  assert.ok(await page.$('[data-rule-run-results] a:focus'));
  run.pending=0;
  run.dispatch_failed=false;
  await page.waitForSelector('[data-rule-run-confirm]',{hidden:true});
  await waitText('Применение завершено');
});
