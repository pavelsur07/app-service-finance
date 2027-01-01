import { dealHref } from '../common/dealRoutes.api';
import { registryUrl } from './deals.api';
import { marginText } from './filters';
import type { Group } from './deals.types';
import { Profitability } from './Profitability';
import type { ProfitReport } from './Profitability';
import { reviewNotes } from '../deal-card/financial';
import { useState } from 'react';
import { ListPicker } from '@/react/shared/filters/ListPicker';
import { searchCounterparties } from '@/react/shared/lib/searchCounterparties';
import { useResource } from '@/react/shared/lib/useResource';
import { formatDateRu } from '@/react/shared/period/periodPresets';
import { Amount } from '@/react/shared/ui/Amount';
import { DropdownMenu } from '@/react/shared/ui/DropdownMenu';
import { Metrics } from '../deal-card/FinancialAction';
import { paidLabel } from '../deal-card/financial';
import type { Summary } from '../deal-card/financial';

interface Report {
    items: Summary[];
    total: number;
    asOf: string;
    totals: Pick<Summary, 'gross' | 'inflow' | 'advance' | 'debt' | 'revenue' | 'cost' | 'profit' | 'vat'> & { margin: string | null };
}

const filters = {
    paid: 'Оплачено', unpaid: 'Без оплат', partial: 'Частичная оплата', debt: 'Есть долг',
    overdue: 'Просрочено', advance: 'Есть аванс', missing: 'Нет реализации', posted: 'Признана выручка',
    review: 'Требуют проверки', loss: 'Убыточные', overrun: 'Перерасход',
};

export function FinancialRegistry(): JSX.Element {
    const [page, setPage] = useState(1);
    const [query, setQuery] = useState('');
    const [party, setParty] = useState({ id: '', label: '' });
    const [group, setGroup] = useState<Group>('');
    const [selection, select] = useState<{ key: string; label: string; page: number } | null>(null);
    const url = registryUrl(query, page, group, selection?.key);
    const { data, dataUrl, loading, error, reload } = useResource<Report | ProfitReport>(url);
    const changeGroup = (next: Group) => {
        setPage(1);
        select(null);
        setGroup(next);
    };

    return <section className="card">
        <div className="card-body">
            <div className="d-flex flex-wrap gap-2 align-items-center mb-3">
                <h2 className="me-auto mb-0">Подтверждённые сделки</h2>
                <div className="btn-group">
                    <button className={'btn' + (!group ? ' btn-primary' : '')} aria-pressed={!group} onClick={() => changeGroup('')}>Сводка</button>
                    <button className={'btn' + (group ? ' btn-primary' : '')} aria-pressed={Boolean(group)} onClick={() => changeGroup('deal')}>Прибыльность</button>
                </div>
            </div>
            <form className="row g-2 align-items-end mb-4" onSubmit={event => {
                event.preventDefault();
                const params = new URLSearchParams();
                new FormData(event.currentTarget).forEach((value, key) => {
                    if (value) params.set(key, String(value));
                });
                if (party.id) params.set('party', party.id);
                setPage(1);
                select(null);
                setQuery(params.toString());
            }}>
                <label className="col-md-3">Номер или название<input className="form-control" name="q" maxLength={120} /></label>
                <div className="col-md-3">
                    <DropdownMenu label={<span className="text-truncate">{party.label || 'Все клиенты'}</span>} ariaLabel="Клиент" buttonClassName="btn w-100 dropdown-toggle" panelClassName="vf-ops-pop">
                        {close => <ListPicker items={party.id ? [party] : []} selectedId={party.id} allLabel="Все клиенты"
                            search={{ placeholder: 'Название или ИНН', ariaLabel: 'Найти контрагента', emptyText: 'Контрагент не найден', load: searchCounterparties }}
                            onSelect={item => { setParty(item ?? { id: '', label: '' }); close(); }} />}
                    </DropdownMenu>
                </div>
                <label className="col-6 col-md-3">Обороты с<input className="form-control" type="date" name="from" /></label>
                <label className="col-6 col-md-3">По дату<input className="form-control" type="date" name="asOf" /></label>
                <label className="col-md-3">Показатель<select className="form-select" name="filter">
                    <option value="">Все</option>{Object.entries(filters).map(([id, name]) => <option value={id} key={id}>{name}</option>)}
                </select></label>
                <label className="col-md-3">НДС<select name="rate" className="form-select">
                    <option value="">Все ставки</option>
                    {[0, 5, 7, 10, 18, 20, 22].map(rate => <option key={rate} value={rate}>{rate}%</option>)}
                    <option value="exempt">Без НДС</option><option value="unknown">Не указан</option>
                </select></label>
                <div className="col-auto"><button type="submit" className="btn btn-primary">Применить</button></div>
            </form>
            {group && <div className="d-flex flex-wrap gap-2 align-items-center mb-3">
                <span>Группировка</span>
                {([['deal', 'Сделки'], ['customer', 'Клиенты'], ['manager', 'Ответственные'], ['project', 'Проекты'], ['center', 'ЦФО']] as const).map(([id, label]) =>
                    <button type="button" className={'btn btn-sm' + (group === id ? ' btn-primary' : '')} key={id} aria-pressed={group === id} onClick={() => changeGroup(id)}>{label}</button>)}
            </div>}
            {selection && <div className="d-flex flex-wrap align-items-center gap-2 mb-3 text-break">
                <button className="btn btn-sm" onClick={() => { setPage(selection.page); select(null); }}>← К группам</button>
                <strong>{selection.label}</strong>
            </div>}
            {loading || (!error && dataUrl !== url) ? <div role="status">Загрузка…</div> : error ? <div role="alert">{error} <button type="button" className="btn" onClick={reload}>Повторить</button></div>
                : data && <>
                    {'months' in data ? <Profitability report={data} detail={group === 'deal' || Boolean(selection)}
                        from={new URLSearchParams(query).get('from')} open={(key, label) => { select({ key, label, page }); setPage(1); }} /> : <>
                    <h3>Обороты за период и остатки на {formatDateRu(data.asOf)}</h3>
                    <Metrics entries={[
                        ['Договоры с НДС', data.totals.gross], ['Поступления за вычетом возвратов', data.totals.inflow], ['Долг', data.totals.debt], ['Аванс', data.totals.advance],
                        ['Выручка без НДС', data.totals.revenue], ['НДС реализации', data.totals.vat], ['Прямые затраты', data.totals.cost], ['Прибыль', data.totals.profit],
                    ]} />
                    <p>Рентабельность {marginText(data.totals.margin)} · Сделок {data.total}</p>
                    {data.total === 0 ? <p>По этим условиям сделок нет.</p> : <div className="table-responsive">
                        <table className="table table-vcenter">
                            <thead><tr><th>Клиент и договор</th><th>Договор с НДС, ₽</th><th>Получено всего, ₽</th><th>Долг / аванс, ₽</th><th>Выручка без НДС, ₽</th><th className="d-none d-md-table-cell">НДС реализации, ₽</th><th>Прибыль, ₽</th></tr></thead>
                            <tbody>{data.items.map(row => <tr key={row.id}>
                                <td><a href={dealHref(row.id)}>{row.customer ?? 'Без клиента'} · {row.number}</a><div>{row.contract_number}</div><div className="small">Реализовано {row.completion ?? 0}% · Остаток <Amount value={row.unrealized} /></div>{reviewNotes(row).map(note => <div key={note} className="small text-warning text-wrap">{note}</div>)}</td>
                                <td><Amount value={row.gross} /></td>
                                <td><Amount value={row.received} /><div className="text-secondary">{paidLabel(row.received, row.gross, row.unallocated, row.adjustment, row.refund_due)}</div></td>
                                <td><Amount value={row.debt} /> / <Amount value={row.advance} /></td>
                                <td><Amount value={row.revenue} /><div className="text-secondary">{row.sale ? 'Проведено' : 'Нет акта'}</div></td>
                                <td className="d-none d-md-table-cell"><Amount value={row.vat} /></td>
                                <td><Amount value={row.profit} />{row.preliminary && <div className="text-secondary">Предварительно</div>}</td>
                            </tr>)}</tbody>
                        </table>
                    </div>}
                    </>}
                    <div className="d-flex align-items-center gap-2 mt-3">
                        <button className="btn" type="button" disabled={page === 1} onClick={() => setPage(page - 1)}>Назад</button>
                        {page}
                        <button className="btn" type="button" disabled={page * 20 >= data.total} onClick={() => setPage(page + 1)}>Далее</button>
                    </div>
                </>}
        </div>
    </section>;
}
