import type { ReactNode } from 'react';
import { formatDateRu } from '@/react/shared/period/periodPresets';

export interface Setup {
    configured:boolean; today:string; startDate:string; currency:string; currencies:Record<string,string>;
    articles:number; accounts:number; initialized:boolean; cashEnabled:boolean; locked:boolean;
    opening:{id:string;date:string}|null; id:string|null;
}
interface Props {
    data:Setup; busy:boolean; editing:boolean; edit:(value:boolean)=>void;
    configure:(currency:string,start:string)=>void; seed:()=>void;
}
interface StepProps {n:number; title:string; done:boolean; wait?:boolean; children:ReactNode; action?:ReactNode}
function Step({n,title,done,wait,children,action}:StepProps):JSX.Element {
    return <section className={'vf-bx-step '+(done?'is-done':wait?'is-wait':'is-now')}>
        <div className="vf-bx-num">{done?<i className="ti ti-check" aria-label="Готово"/>:n}</div>
        <div><h2>{title}</h2>{children}</div>{action}
    </section>;
}
export function SetupSteps({data:d,busy,editing,edit,configure,seed}:Props):JSX.Element {
    return <>
        <Step n={1} title="Валюта и дата" done={d.configured} action={!editing && !d.initialized && <button className="btn" disabled={busy} onClick={()=>edit(true)}>Изменить</button>}>
            {editing && !d.initialized ? <form className="vf-bx-form" onSubmit={e=>{
                e.preventDefault();
                const values=new FormData(e.currentTarget);
                configure(String(values.get('currency') ?? d.currency),String(values.get('date')));
            }}>
                <label>Валюта<select className="form-select" name="currency" defaultValue={d.currency} disabled={busy || d.locked}>
                    {Object.entries(d.currencies).map(([code,name])=><option key={code} value={code}>{code} · {name}</option>)}
                </select>{d.locked && <small>Есть документы. Валюту изменить нельзя.</small>}</label>
                <label>Дата начала учёта<input className="form-control" type="date" name="date" required max={d.today} defaultValue={d.startDate} disabled={busy}/></label>
                <button className="btn btn-primary" disabled={busy}>Сохранить</button>
            </form> : <p>{d.currency} · {formatDateRu(d.startDate)}</p>}
            {d.id && <a href={'/balance/history/book/'+d.id}>История</a>}
        </Step>
        <Step n={2} title="Статьи и счета" done={d.articles>0} wait={!d.configured}
            action={d.articles ? <div className="btn-list"><a className="btn" href="/balance/structure/">Статьи</a><a className="btn" href="/balance/accounts">Счета</a></div>
                : <button className="btn" disabled={busy || !d.configured} onClick={seed}>Создать типовую структуру</button>}>
            <p>Статей {d.articles} · Счетов {d.accounts}</p>
        </Step>
        <Step n={3} title="Начальные остатки" done={d.initialized} wait={!d.articles}
            action={!d.initialized && d.configured && (d.articles>0 || d.opening) && <a className="btn btn-primary" href={'/balance/documents/'+(d.opening?.id ?? 'new')}>{d.opening?'Продолжить':'Ввести остатки'}</a>}>
            <p>{d.initialized?'Учёт начат':'Проведите документ начальных остатков.'}</p>
            {d.opening && d.opening.date!==d.startDate && <div role="alert" className="alert alert-warning">Исправьте дату в черновике начальных остатков.</div>}
        </Step>
        <Step n={4} title="Проводки ДДС" done={d.cashEnabled} wait={!d.initialized}
            action={d.initialized && <a className="btn" href="/balance/cash">Настроить проводки</a>}>
            <p>{d.cashEnabled?'Проводки включены':'Необязательный шаг'}</p>
        </Step>
    </>;
}
