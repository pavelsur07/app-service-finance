import { AccountCell } from '../common/AccountCell';
import type { PickAccount } from '../common/accountItems';
import { direction } from './target';

interface Line {accountId:string; amount:string}
interface Props {
    rows:Line[]; setRows:(rows:Line[])=>void; choices:PickAccount[];
    amounts:bigint[]|null; delta:bigint|null; side:string; money:(value:bigint)=>string;
}
export function TargetLines({choices,rows,setRows,amounts,delta,side,money}: Props): JSX.Element {
    const update = (index:number,patch:Partial<Line>):void => setRows(rows.map((row,i)=>i === index ? {...row,...patch} : row));
    return <>
        <div className="form-label">Второй счёт</div>
        {rows.map((row,index)=>{
            const account = choices.find(a=>a.id === row.accountId) ?? null;
            const amount = amounts?.[index];
            return <div key={index} className="vf-bx-line">
                <div><AccountCell accounts={choices} account={account} taken={new Set(rows.filter(r=>r!==row).map(r=>r.accountId))}
                    label={'Счёт ' + (index+1)} onSelect={accountId=>update(index,{accountId})}/>
                    {account && !!delta && <small>{direction(delta,side === account.side) === 'increase' ? 'Увеличится' : 'Уменьшится'}</small>}
                </div>
                {index === rows.length-1 ? <div className="vf-bx-auto">{amount === undefined ? '—' : money(amount)}</div>
                    : <input className="form-control" aria-label={'Сумма ' + (index+1)} value={row.amount} onChange={e=>update(index,{amount:e.target.value})}/>}
                {rows.length > 1 && <button className="btn btn-icon" aria-label="Убрать строку" onClick={()=>setRows(rows.filter(r=>r!==row))}>×</button>}
            </div>;
        })}
        {!!delta && !amounts && <div role="alert" className="text-danger">Проверьте суммы. Для последнего счёта должна остаться часть разницы.</div>}
        {rows.length < choices.length && <button className="btn btn-link" onClick={()=>setRows([...rows,{accountId:'',amount:''}])}>{rows.length === 1 ? 'Разделить на несколько счетов' : 'Добавить счёт'}</button>}
        {!choices.length && <p>Нет доступных счетов.</p>}
    </>;
}
