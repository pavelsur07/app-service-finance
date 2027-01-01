import { EmptyState } from '@/react/shared/ui/EmptyState';
import { formatDateRu } from '@/react/shared/period/periodPresets';
import { formatShort } from '../common/money';
import { tabs,type Tab,type State,type Overview,type Retry } from './sync';

interface Props {data:Overview; state:State; navigate:(state:State)=>void; retry:Retry; busy:boolean}
const inWork=(status:string):boolean=>status==='queued'||status==='processing';

export function SyncView({data:d,state,navigate,retry,busy}:Props):JSX.Element {
    const today=d.date===d.today;
    const setup=d.cash.items.filter(item=>item.status==='setup');
    const issues=d.issues+d.oldSnapshots+d.pending;
    const rows=[];
    if (state.tab==='history') {
        for (const [i,event] of d.history.entries()) {
            rows.push(<div className="vf-bx-li" key={event.date+i}>
                <div><b>{event.name ?? 'ДДС'}</b> · {event.created_at.slice(0,16)} · {event.result}
                    {event.name && <span> · за {formatDateRu(event.date)}</span>}
                    {event.attempts!==undefined && <span> · Попыток {event.attempts}</span>}
                </div>
                {event.source && <a href={'/balance/cash?source='+event.source}>
                    {event.payment ? [event.payment.description,formatShort(BigInt(event.payment.amount),event.payment.digits),event.payment.symbol].join(' ') : 'Операция'}
                </a>}
                {event.document && <a href={'/balance/documents/'+event.document}>Открыть проводку</a>}
            </div>);
        }
    } else {
        if (state.tab==='issues' && setup.length) rows.push(<div className="vf-bx-li" key="setup">
            <div><b>{setup.length} операций ждут счёт</b><div>{[...new Set(setup.map(i=>i.detail))].join(' ')}</div></div>
            <a href={setup[0]?.url}>Разбор</a>
        </div>);
        for (const row of d.cash.items) {
            if (row.status==='setup' || inWork(row.status)!==(state.tab==='work')) continue;
            rows.push(<div className="vf-bx-li" key={row.source}>
                <div><b>{row.label}</b> {row.detail}
                    {row.payment && row.paymentUrl && <div><a href={row.paymentUrl}>{row.payment.description} {formatShort(BigInt(row.payment.amount),row.payment.digits)} {row.payment.symbol}</a></div>}
                </div>
                {row.action==='periods' ? <a href="/balance/periods">К периодам</a> : row.action==='statement' ? <a href="/balance/statement">Проверить остатки</a> : <a href={row.url}>Разбор</a>}
                {today && row.status==='error' && <button className="btn" disabled={busy} onClick={()=>retry('cash',row.source)}>Повторить</button>}
            </div>);
        }
        for (const store of d.stores) {
            if (store.status==='off' || (store.status==='posted' && store.date===d.date) || inWork(store.status)!==(state.tab==='work')) continue;
            rows.push(<div className="vf-bx-li" key={store.connection+store.name}>
                <div><b>{store.name}</b> {store.status==='posted'?'Устарел · ':''}{store.detail}</div>
                {today && d.writeStores && store.retryable && store.snapshot && <button className="btn" disabled={busy} onClick={()=>retry('store',store.snapshot ?? undefined)}>{store.retryLabel}</button>}
            </div>);
        }
    }
    const page=Math.min(state.page,Math.max(1,Math.ceil(rows.length/50)));
    return <>
        {!d.connected ? <div className="vf-br-start"><h2>Источники не подключены</h2><a href="/balance/cash">Настроить проводки</a></div>
            : issues ? <div className="alert alert-warning">Баланс может быть неполным · Исправить {d.issues} · Устарело {d.oldSnapshots} · В работе {d.pending}</div>
                : <div className="vf-bx-ok">Все источники синхронизированы</div>}
        {!d.readStores && <p className="mx-3">Склады не проверены: нет доступа</p>}
        <div className="vf-bx-h"><h2>Источники</h2></div>
        <div className="vf-bx-src"><b>Деньги</b><span>{d.cash.enabled?'Подключено':'Выключено'}</span>
            <span>Проведено {d.cash.counts.posted} · Ошибок {d.cash.counts.error} · Настройка {d.cash.counts.setup}</span>
            <a href={'/balance/cash?through='+d.date}>Сверка</a></div>
        {d.stores.map(store=><div key={store.connection+store.name} className="vf-bx-src"><b>{store.name}</b>
            <span>{store.status==='posted' && store.date!==d.date?'Устарел':store.date}</span><span>{store.detail}</span></div>)}
        <p className="mx-3 text-muted">Здесь только зарегистрированные операции. Для платежей до подключения ДДС выполните сверку</p>
        <div className="vf-bx-h"><div className="vf-dl-tabs btn-list">
            {(Object.keys(tabs) as Tab[]).map(tab=><button key={tab} className={state.tab===tab?'btn btn-primary':'btn'} aria-pressed={state.tab===tab}
                onClick={()=>navigate({...state,tab,page:1})}>{tabs[tab]}</button>)}
        </div>
        {today && state.tab==='issues' && d.cash.items.some(i=>i.status==='error'||i.status==='setup') &&
            <button className="btn" disabled={busy} onClick={()=>retry('all')}>Повторить обработку</button>}</div>
        {rows.length ? rows.slice((page-1)*50,page*50) : <EmptyState as="p">Нет записей</EmptyState>}
        {rows.length>50 && <div className="btn-list m-3">
            <button className="btn" disabled={page===1} onClick={()=>navigate({...state,page:page-1})}>Назад</button>
            <span>{page} из {Math.ceil(rows.length/50)}</span>
            <button className="btn" disabled={page*50>=rows.length} onClick={()=>navigate({...state,page:page+1})}>Далее</button>
        </div>}
    </>;
}
