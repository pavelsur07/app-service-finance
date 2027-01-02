import { dealHref, documentHref } from '../common/dealRoutes.api';
import { formatDateRu } from '@/react/shared/period/periodPresets';
import { Amount } from '@/react/shared/ui/Amount';
import { Metrics } from '../deal-card/FinancialAction';
import { marginText } from './filters';

interface Result {
    revenue: string;
    cost: string;
    profit: string;
}

interface Indicators extends Result {
    deals: number;
    losses: number;
    missing: number;
    preliminary: number;
    margin: string | null;
    plan: string | null;
    plannedProfit: string | null;
    variance: string | null;
}

interface Basis {
    number: string;
    day: string;
    id: string;
    signedAt: string;
    financeId: string | null;
    costId: string | null;
    correction: boolean;
    revenue: string;
    cost: string;
}

export interface ProfitReport {
    total: number;
    asOf: string;
    totals: Indicators;
    months: (Result & { month: string })[];
    items: (Indicators & {
        key: string;
        number: string | null;
        label: string;
        documents: Basis[];
    })[];
}

interface MoneyProps { value: string | null }
interface DocumentsProps { rows: Basis[] }

function Money({ value }: MoneyProps): JSX.Element {
    return value == null ? <>—</> : <Amount value={value} />;
}

function Documents({ rows }: DocumentsProps): JSX.Element {
    return <details className="mt-1">
        <summary>Документы ({rows.length})</summary>
        {rows.map(row => {
            const label = (row.correction ? 'Корректировка' : 'Реализация') + ' № ' + row.number + ' от ' + formatDateRu(row.signedAt);
            return <div key={row.id} className="mt-2 text-wrap">
                {row.financeId ? <a href={documentHref(row.financeId)} target="_blank" rel="noreferrer">{label}</a> : label}
                {row.signedAt !== row.day && <div>Признано {formatDateRu(row.day)}</div>}
                <div>Выручка <Money value={row.revenue} /></div>
                {!row.correction && <div>
                    {row.costId ? <a href={documentHref(row.costId)} target="_blank" rel="noreferrer">Документ затрат</a> : 'Затраты'} · <Money value={row.cost} />
                </div>}
            </div>;
        })}
    </details>;
}

interface ProfitabilityProps {
    report: ProfitReport;
    detail: boolean;
    open: (key: string, label: string) => void;
    from: string | null;
}

export function Profitability({ report, detail, open, from }: ProfitabilityProps): JSX.Element {
    const { totals, items, months, asOf } = report;
    return <>
        <h3>Валовая прибыль {from ? 'с ' + formatDateRu(from) : 'с начала учёта'} по {formatDateRu(asOf)}</h3>
        <p className="text-secondary">По признанным реализациям и корректировкам без НДС. Оплата не влияет на прибыль. Группы определены по условиям договора на конец периода.</p>
        {!report.total ? <p>За период нет подходящих реализаций или корректировок.</p> : <>
            <Metrics entries={[
                ['Выручка без НДС', totals.revenue], ['Прямые затраты', totals.cost], ['Валовая прибыль', totals.profit],
                ['План затрат', totals.plan], ['Прибыль по смете', totals.plannedProfit], ['Отклонение прибыли', totals.variance],
            ]} />
            <p>Рентабельность <strong>{marginText(totals.margin)}</strong> · Сделок {totals.deals} · Убыточных {totals.losses}</p>
            <p className="small text-secondary">Прибыль по смете рассчитана при фактической выручке по плану затрат выполненной части. Минус в отклонении означает перерасход. При неположительной выручке рентабельность не рассчитывается.</p>
            {(totals.missing > 0 || totals.preliminary > 0) && <div className="alert alert-warning">
                {totals.missing > 0 && <div>Без сопоставимой сметы за период — {totals.missing}. Суммарный план и отклонение скрыты.</div>}
                {totals.preliminary > 0 && <div>Предварительная прибыль по сделкам — {totals.preliminary}. Проверьте расходы и входной НДС.</div>}
            </div>}
            <details className="mb-3" open={months.length > 1 && months.length <= 6}>
                <summary>Динамика по месяцам с операциями, ₽</summary>
                <div className="table-responsive">
                    <table className="table table-sm text-end mb-0">
                        <thead><tr><th className="text-start">Месяц</th><th>Выручка</th><th>Затраты</th><th>Прибыль</th></tr></thead>
                        <tbody>{months.map(m => <tr key={m.month}>
                            <th className="text-start">{m.month.slice(5)}.{m.month.slice(0, 4)}</th>
                            <td><Money value={m.revenue} /></td><td><Money value={m.cost} /></td><td><Money value={m.profit} /></td>
                        </tr>)}</tbody>
                    </table>
                </div>
            </details>
            <h3>{detail ? 'Сделки и документы' : 'Результаты по группам'} · ₽</h3>
            <div className="table-responsive">
                <table className="table table-vcenter text-end">
                    <thead><tr><th className="text-start">{detail ? 'Клиент и сделка' : 'Группа'}</th><th>Прибыль</th><th>Рентабельность</th>
                        <th>Выручка</th><th>Затраты</th><th>План затрат</th><th>Прибыль по смете</th><th>Отклонение</th></tr></thead>
                    <tbody>{items.map(row => <tr key={row.key}>
                        <td className="text-start text-break">
                            {detail ? <>
                                <a href={dealHref(row.key)} target="_blank" rel="noreferrer">{row.label} · {row.number}</a>
                                <Documents rows={row.documents} />
                            </> : <>
                                <button type="button" className="btn btn-link p-0 text-wrap text-start" onClick={() => open(row.key, row.label)}>{row.label}</button>
                                <div className="small">Сделок {row.deals} · Убыточных {row.losses}</div>
                            </>}
                            {row.preliminary > 0 && <div className="small text-warning">Предварительно</div>}
                        </td>
                        <td><Money value={row.profit} />{row.profit.startsWith('-') && <div className="small text-warning">Убыток</div>}</td>
                        <td>{marginText(row.margin)}</td><td><Money value={row.revenue} /></td><td><Money value={row.cost} /></td>
                        <td><Money value={row.plan} /></td><td><Money value={row.plannedProfit} /></td><td><Money value={row.variance} /></td>
                    </tr>)}</tbody>
                </table>
            </div>
        </>}
    </>;
}
