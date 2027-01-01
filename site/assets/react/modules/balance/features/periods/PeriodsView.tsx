import { formatDateRu } from '@/react/shared/period/periodPresets';
import { useResource } from '@/react/shared/lib/useResource';
import { manualEffect } from '../cash/accrualModel';
import { formatMinor, withSymbol } from '../common/money';
import type { Periods } from './PeriodsWidget';

export function monthName(month: string): string {
    const label = new Date(month).toLocaleDateString('ru-RU', { month:'long',year:'numeric', timeZone:'UTC' });
    return label.charAt(0).toUpperCase() + label.slice(1).replace(/ г\.$/, '');
}

interface Result {
    month: string;
    through: string;
    asset: string;
    checks: {completed:boolean; equal:boolean; states:boolean; cash?:boolean; accruals?:boolean};
    drafts: number;
    error: string | null;
    cash: {total:number;missing:number} | null;
    accruals: {total:number;missing:number;manualAmount:string;manualPartial:number} | null;
    /** Документы ОПиУ, которые проводят вручную. */
    manual: number;
}

interface ChecksProps {page: Periods; month:string; loading:boolean; onClose:()=>void; reload:()=>void}

export function Checks({page,month,loading,onClose,reload}: ChecksProps): JSX.Element {
    const check = useResource<Result>('/api/balance/periods/check');
    const data = check.data?.month === month ? check.data : null;
    const pending = check.loading || loading;
    const blocked = pending || !data || !!data.error;
    return <section className="card vf-sec mb-4" aria-label="Следующий месяц">
        <div className="vf-bx-next"><div>
            <h2>{monthName(month)}</h2>
            {pending ? <p role="status">Проверяем остатки и проводки ДДС…</p>
                : !data ? <p role="alert">{check.error ?? 'Периоды изменились.'} <button className="btn" onClick={check.error ? check.reload : () => { reload(); check.reload(); }}>Повторить</button></p>
                : <>
                    <p>{data.error ?? 'Проверки пройдены, месяц можно закрыть.'}</p>
                    <ul className="vf-bd-checks">
                        <Row ok={data.checks.completed} title="Месяц закончился, предыдущий закрыт"/>
                        <Row ok={data.checks.equal} title="Актив и пассив равны" hint={withSymbol(formatMinor(BigInt(data.asset),page.digits),page.symbol) + ' на конец месяца'}/>
                        <Row ok={data.checks.states} title="Остатки совпадают с документами"/>
                        {data.checks.cash !== undefined && <Row ok={data.checks.cash} title="Проводки ДДС сверены"
                            hint={data.cash ? 'Операций ' + data.cash.total + ', пропущено ' + data.cash.missing : 'Сверку проводит владелец'}
                            link={data.cash ? '/balance/cash?through=' + data.through : undefined} action="Открыть сверку"/>}
                        {data.checks.accruals !== undefined && <Row ok={data.checks.accruals} title="Документы ОПиУ начислены"
                            hint={data.accruals ? 'Документов ' + data.accruals.total + ', пропущено ' + data.accruals.missing : 'Сверку проводит владелец'}
                            link={data.accruals ? '/balance/cash?tab=accruals&through=' + data.through : undefined} action="Открыть начисления"/>}
                        {data.manual > 0 && <Row ok={false} warning title={'Документы ОПиУ, которые проводят вручную · ' + data.manual}
                            hint={(data.accruals ? manualEffect(withSymbol(formatMinor(BigInt(data.accruals.manualAmount),page.digits),page.symbol), data.manual, data.accruals.manualPartial).trim() + ' ' : '') + 'Закрытию не мешают. Проверьте, что они проведены: сервис их не учитывает.'}
                            link={data.accruals ? '/balance/cash?tab=accruals&through=' + data.through : undefined} action="Посмотреть документы"/>}
                        <Row ok={!data.drafts} warning title={'Черновики с датой месяца · ' + data.drafts}
                            hint={data.drafts ? 'Не входят в суммы и не мешают закрытию.' : undefined}
                            link={data.drafts ? '/balance/journal?status=draft&from=' + month + '&to=' + data.through : undefined} action="Посмотреть черновики"/>
                    </ul>
                </>}
        </div><div className="vf-bx-side">
            {page.permissions.manage_periods ? <>
                <button className="btn btn-primary" disabled={blocked} onClick={onClose}>Закрыть месяц</button>
                <p>{blocked ? 'Кнопка станет доступна после успешной проверки.' : 'Открыть снова можно только последний закрытый месяц.'}</p>
            </> : <p>Закрывает сотрудник с правом «Закрывать месяцы».</p>}
        </div></div>
    </section>;
}

interface RowProps {ok:boolean; title:string; hint?:string; warning?:boolean; link?:string; action?:string}

function Row({ok,title,hint,warning,link,action}:RowProps): JSX.Element {
    return <li className={ok ? 'is-ok' : warning ? 'is-warn' : 'is-bad'}>
        <i className={ok ? 'ti ti-circle-check' : 'ti ti-alert-circle'} aria-hidden="true"/>
        <span><b>{title}</b>{hint && <span>{hint}</span>}</span>
        {link && <a href={link}>{action}</a>}
    </li>;
}

interface MonthsProps {page: Periods; reopen:(month:string)=>void}

export function Months({page,reopen}:MonthsProps): JSX.Element {
    return <section className="card vf-sec mb-4" aria-label="Все месяцы">
        <div className="vf-bx-h"><h2>Все месяцы</h2></div>
        <table className="table card-table vf-bx-table text-break">
            <thead><tr><th>Месяц</th><th>Состояние</th><th>Комментарий</th><th>Кто и когда</th><th aria-label="Действия"/></tr></thead>
            <tbody>{page.months.map((row,index) => <tr key={row.month}>
                <td>{monthName(row.month)}</td>
                <td><span className={row.closed ? 'badge bg-green-lt' : 'badge bg-secondary-lt'}>
                    {row.closed ? 'Закрыт' : index === 0 ? 'Текущий' : row.id ? 'Открыт снова' : 'Открыт'}
                </span></td>
                <td className="is-wide">{row.reason}</td>
                <td className="is-wide">{row.author}{row.time && <div className="vf-bx-sub">{formatDateRu(row.time.slice(0,10)) + ', ' + row.time.slice(11,16)}</div>}</td>
                <td className="is-wide"><div className="btn-list justify-content-end">
                    {row.month === page.last && page.permissions.reopen_periods && <button className="btn btn-sm" onClick={() => reopen(row.month)}>Открыть снова</button>}
                    {row.id && <a href={'/balance/history/period/' + row.id}>История</a>}
                </div></td>
            </tr>)}</tbody>
        </table>
    </section>;
}
