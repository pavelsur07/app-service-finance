import { EmptyState } from '@/react/shared/ui/EmptyState';
import { CHARGE_TYPES, NEW_DEAL, dealHref, editHref } from '../common/dealRoutes.api';
import '../common/deals.css';
import { OptionPill } from '../common/OptionPill';
import { SearchBox } from '@/react/shared/filters/SearchBox';
import { SortHeader } from '@/react/shared/ui/SortHeader';
import { nextSort, type SortState } from '@/react/shared/ui/sort';
import { DropdownMenu } from '@/react/shared/ui/DropdownMenu';
import { TableSkeleton } from '@/react/shared/ui/Skeleton';
import { NoticeBar } from '@/react/shared/ui/Notice';
import { percent, positions } from '../common/metrics';
import { formatDecimal } from '@/react/shared/format/amount';
import { pluralRu } from '@/react/shared/format/plural';
import { navClick } from '@/react/shared/lib/navClick';
import { PeriodFilter } from '@/react/shared/period/PeriodFilter';
import { formatDateRu } from '@/react/shared/period/periodPresets';
import { Amount } from '@/react/shared/ui/Amount';
import { Pagination } from '@/react/shared/ui/Pagination';
import { STATUS_CLASS } from '../common/status';
import type { DealPage, Option } from './deals.types';
import { optionLabel, withFilter } from './filters';
import type { Filters } from './filters';

export interface DealsViewProps {
    canWrite: boolean;
    statuses: readonly Option[];
    channels: readonly Option[];
    filters: Filters;
    onChange: (filters: Filters) => void;
    types: Option[];
    resetHref: string;
    onResetAll: () => void;
    data: DealPage | null;
    loading: boolean;
    error: string | null;
    invalidFilters: boolean;
    /** `null` — повтор не поможет (нет доступа). */
    onRetry: (() => void) | null;
    page: number;
    pageHref: (page: number) => string;
    onPage: (page: number) => void;
}

/** Экран «Сделки» по образцу «Операций ДДС», только пропсы. */
export function DealsView(props: DealsViewProps): JSX.Element {
    const { data, filters, statuses, channels } = props;
    const items = data?.items ?? [];
    const total = data?.total ?? 0;
    const set = (patch: Filters): void => props.onChange(withFilter(filters, patch));

    const filtered = Boolean(filters.q || filters.channel || filters.status || filters.dateFrom || filters.dateTo);
    const order: SortState = { sort: filters.sort ?? 'date', dir: filters.dir === 'asc' ? 'asc' : 'desc' };
    const sort = (key: string, label: string, className = 'text-end') => (
        <SortHeader
            active={order.sort === key}
            dir={order.dir}
            onSort={() => set(nextSort(order, key))}
            className={className}
        >
            {label}
        </SortHeader>
    );
    const counts = data?.statusCounts ?? {};
    const totals = data?.totals;
    const tabs = [
        ['', 'Все'],
        ['draft', 'Черновики'],
        ['confirmed', 'Подтверждённые'],
        ['cancelled', 'Отменённые'],
    ];
    const placeholder = 'Номер, название или контрагент';
    if (data && !total && !filtered && !props.loading)
        return (
            <div className="card vf-dl-empty">
                <span className="vf-dl-empty__icon">
                    <i className="ti ti-briefcase" />
                </span>
                <h2>Сделок пока нет</h2>
                <p>
                    Сделка собирает продажу целиком: позиции, прямые расходы и оплаты. Так видно маржу по каждому заказу, а
                    не только по месяцу.
                </p>
                <div className="btn-list">
                    {props.canWrite && (
                        <a href={NEW_DEAL} className="btn btn-primary">
                            Создать сделку
                        </a>
                    )}
                    <a className="btn" href={CHARGE_TYPES}>
                        Настроить типы расходов
                    </a>
                </div>
            </div>
        );
    return (
        <div className="card cashflow-ops vf-ops vf-dl">
            <div className="vf-dl-bar">
                <SearchBox
                    key={filters.q ?? ''}
                    value={filters.q ?? ''}
                    placeholder={placeholder}
                    ariaLabel={placeholder}
                    onSubmit={(q) => set({ q })}
                />
                <PeriodFilter
                    from={filters.dateFrom ?? ''}
                    to={filters.dateTo ?? ''}
                    onChange={(dateFrom, dateTo) => set({ dateFrom, dateTo })}
                    onReset={() => set({ dateFrom: '', dateTo: '' })}
                />
                <OptionPill
                    name="Канал"
                    options={channels}
                    value={filters.channel ?? ''}
                    allLabel="Все каналы"
                    onSelect={(channel) => set({ channel })}
                />
                {filtered && (
                    <a className="btn btn-link vf-dl-reset" href={props.resetHref} onClick={navClick(props.onResetAll)}>
                        Сбросить
                    </a>
                )}
            </div>
            <div className="vf-dl-bar vf-dl-bar--sub">
                <div className="vf-seg vf-dl-tabs" role="group" aria-label="Статус сделки">
                    {tabs.map(([status, label]) => (
                        <button
                            type="button"
                            key={status}
                            aria-pressed={(filters.status ?? '') === status}
                            className={(filters.status ?? '') === status ? 'active' : ''}
                            onClick={() => set({ status })}
                        >
                            {label}{' '}
                            <span className="vf-dl-n">
                                {!data ? '…' : status ? counts[status] : Object.values(counts).reduce((a, b) => a + b, 0)}
                            </span>
                        </button>
                    ))}
                </div>
                {totals && (
                    <dl className={'vf-dl-tot' + (props.loading ? ' opacity-50' : '')}>
                        {[
                            ['amount', 'Сумма'],
                            ['directCost', 'Прямые расходы'],
                            ['margin', 'Маржа'],
                        ].map(([key, label]) => (
                            <div key={key}>
                                <dt>{label}, ₽</dt>
                                <dd
                                    className={
                                        'vf-dl-tot__v' + (key === 'margin' && Number(totals.margin) < 0 ? ' is-neg' : '')
                                    }
                                >
                                    <Amount value={totals[key]} />
                                    {key === 'margin' && Number(totals.amount) !== 0 && (
                                        <span className="vf-dl-tot__pct">{percent(totals.margin, totals.amount)}</span>
                                    )}
                                </dd>
                            </div>
                        ))}
                    </dl>
                )}
            </div>
            {props.error && (
                <div className="m-3">
                    <NoticeBar
                        notice={{ text: props.error, variant: 'danger' }}
                        onClose={props.invalidFilters ? props.onResetAll : (props.onRetry ?? props.onResetAll)}
                    />
                    {props.onRetry && (
                        <button className="btn" onClick={props.onRetry}>
                            Повторить
                        </button>
                    )}
                </div>
            )}
            {props.loading && !data && (
                <div className="table-responsive">
                    <TableSkeleton label="Загрузка сделок" columns={['Сделка', 'Статус', 'Сумма', 'Маржа']} />
                </div>
            )}
            {data && !total && !props.loading && (
                <EmptyState>
                    <h2>Сделки не найдены</h2>
                    <button className="btn" onClick={props.onResetAll}>
                        Сбросить фильтры
                    </button>
                </EmptyState>
            )}
            {items.length > 0 && (
                <div
                    ref={(el) => el?.toggleAttribute('inert', props.loading)}
                    aria-busy={props.loading}
                    className={'table-responsive' + (props.loading ? ' opacity-50' : '')}
                >
                    <table className="table card-table table-vcenter vf-dl-table">
                        <thead>
                            <tr>
                                <th>Сделка</th>
                                <th className="vf-dl-c-party">Контрагент и канал</th>
                                {sort('date', 'Дата признания', 'vf-dl-c-date')}
                                <th>Статус</th>
                                {sort('amount', 'Сумма, ₽')}
                                <th className="vf-dl-c-cost text-end">Прямые расходы, ₽</th>
                                {sort('margin', 'Маржа, ₽')}
                                {props.canWrite && <th />}
                            </tr>
                        </thead>
                        <tbody>
                            {items.map((row) => {
                                const url = dealHref(row.id),
                                    channel = optionLabel(channels, row.channel),
                                    type = optionLabel(props.types, row.type),
                                    neg = Number(row.margin) < 0 ? ' is-neg' : '';
                                return (
                                    <tr
                                        key={row.id}
                                        className={'vf-dl-row' + (row.status === 'cancelled' ? ' is-cancelled' : '')}
                                    >
                                        <td className="vf-dl-c-deal">
                                            <a href={url} className={'vf-dl-title' + (row.title ? '' : ' is-auto')}>
                                                {row.title || type + ' · ' + channel}
                                            </a>
                                            <div className="vf-dl-num">{row.number}</div>
                                        </td>
                                        <td className="vf-dl-c-party">
                                            <span className={'vf-dl-party' + (row.counterparty ? '' : ' is-none')}>
                                                {row.counterparty?.name ?? 'Без контрагента'}
                                            </span>
                                            <div className="vf-dl-sub">
                                                {channel} · {type}
                                            </div>
                                        </td>
                                        <td className="vf-dl-c-date text-nowrap">{formatDateRu(row.recognized_at)}</td>
                                        <td>
                                            <span className={'badge vf-status ' + STATUS_CLASS[row.status]}>
                                                {optionLabel(statuses, row.status)}
                                            </span>
                                        </td>
                                        <td className="text-end">
                                            {row.itemCount ? <Amount value={row.total_amount} /> : '—'}
                                            <div className="vf-dl-sub">
                                                {row.itemCount ? positions(row.itemCount) : 'нет позиций'}
                                            </div>
                                        </td>
                                        <td className="vf-dl-c-cost text-end">
                                            {Number(row.total_direct_cost) ? (
                                                <Amount value={row.total_direct_cost} />
                                            ) : (
                                                <>
                                                    <span className="vf-dl-zero">0</span>
                                                    <div className="vf-dl-sub">расходов нет</div>
                                                </>
                                            )}
                                        </td>
                                        <td className="text-end">
                                            <div className={'vf-dl-m' + neg}>
                                                <Amount value={row.margin} />
                                            </div>
                                            <div className={'vf-dl-pct' + neg}>{percent(row.margin, row.total_amount)}</div>
                                        </td>
                                        {props.canWrite && (
                                            <td className="vf-dl-act">
                                                <DropdownMenu
                                                    ariaLabel={'Действия ' + row.number}
                                                    label={<i className="ti ti-dots" />}
                                                    buttonClassName="btn vf-ops-icon"
                                                >
                                                    {() => (
                                                        <>
                                                            <a className="dropdown-item" href={url}>
                                                                Открыть карточку
                                                            </a>
                                                            {row.status === 'draft' && (
                                                                <a className="dropdown-item" href={editHref(row.id)}>
                                                                    Изменить
                                                                </a>
                                                            )}
                                                        </>
                                                    )}
                                                </DropdownMenu>
                                            </td>
                                        )}
                                    </tr>
                                );
                            })}
                        </tbody>
                    </table>
                </div>
            )}
            {data && total > 0 && (
                <div className="vf-dl-foot">
                    {formatDecimal(String(total), 0)} {pluralRu(total, ['сделка', 'сделки', 'сделок'])}
                    {counts.cancelled > 0 && (!filters.status || filters.status === 'cancelled') && (
                        <span className="vf-dl-foot__note">
                            <i className="ti ti-info-circle" />
                            Итоги без отменённых
                        </span>
                    )}
                    <Pagination
                        page={props.page}
                        perPage={data.limit}
                        total={total}
                        hrefFor={props.pageHref}
                        onPage={props.onPage}
                    />
                </div>
            )}
        </div>
    );
}
