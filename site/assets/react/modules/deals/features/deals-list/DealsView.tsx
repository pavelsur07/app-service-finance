import { AppliedFilters } from '@/react/shared/filters/AppliedFilters';
import type { AppliedFilter } from '@/react/shared/filters/AppliedFilters';
import { FilterPill } from '@/react/shared/filters/FilterPill';
import { ListPicker } from '@/react/shared/filters/ListPicker';
import { formatDecimal } from '@/react/shared/format/amount';
import { pluralRu } from '@/react/shared/format/plural';
import { navClick } from '@/react/shared/lib/navClick';
import { PeriodFilter } from '@/react/shared/period/PeriodFilter';
import { formatDateRu } from '@/react/shared/period/periodPresets';
import { Amount } from '@/react/shared/ui/Amount';
import { Pagination } from '@/react/shared/ui/Pagination';
import type { DealPage, DealRow, Option } from './deals.types';
import { optionLabel, withFilter } from './filters';
import type { Filters } from './filters';

const NEW_DEAL = '/deals/new';

const STATUS_CLASS: Record<DealRow['status'], string> = {
    draft: 'bg-secondary-lt',
    confirmed: 'bg-green-lt',
    cancelled: 'bg-red-lt',
    closed: 'bg-azure-lt',
};

export interface DealsViewProps {
    canWrite: boolean;
    statuses: readonly Option[];
    channels: readonly Option[];
    filters: Filters;
    onChange: (filters: Filters) => void;
    applied: AppliedFilter[];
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

    return (
        <>
            <div className="vf-ops-head">
                <div className="vf-ops-head__title">
                    <nav aria-label="Путь">
                        <ol className="breadcrumb">
                            <li className="breadcrumb-item">Сделки</li>
                            <li className="breadcrumb-item active" aria-current="page">Реестр сделок</li>
                        </ol>
                    </nav>
                    <h1>Сделки</h1>
                    <p className="vf-ops-head__lead">Продажи и услуги с прямыми расходами и маржой по каждой сделке.</p>
                </div>
                {props.canWrite && (
                    <div className="btn-list d-print-none">
                        <a href={NEW_DEAL} className="btn btn-primary">
                            <i className="ti ti-plus me-1" aria-hidden="true" />
                            Создать
                        </a>
                    </div>
                )}
            </div>

            <div className="card cashflow-ops vf-ops mb-4">
                <div className="vf-ops-filterbar d-print-none">
                    <div className="vf-ops-filterbar__row">
                        <PeriodFilter
                            from={filters.dateFrom ?? ''}
                            to={filters.dateTo ?? ''}
                            onChange={(dateFrom, dateTo) => set({ dateFrom, dateTo })}
                            onReset={() => set({ dateFrom: '', dateTo: '' })}
                        />
                        <OptionPill name="Статус" allLabel="Все статусы" options={statuses} value={filters.status ?? ''} onSelect={(status) => set({ status })} />
                        <OptionPill name="Канал" allLabel="Все каналы" options={channels} value={filters.channel ?? ''} onSelect={(channel) => set({ channel })} />
                    </div>
                </div>
                <AppliedFilters items={props.applied} resetHref={props.resetHref} onResetAll={props.onResetAll} />

                <div className="vf-ops-bar" role="status" aria-live="polite">
                    {data === null ? <>&nbsp;</> : `Найдено ${formatDecimal(String(total), 0)} ${pluralRu(total, ['сделка', 'сделки', 'сделок'])}`}
                </div>

                {props.error !== null && (
                    <div className="alert alert-danger m-3 d-flex align-items-center justify-content-between gap-2" role="alert">
                        <span>{props.error}</span>
                        {props.invalidFilters
                            ? <a href={props.resetHref} className="btn btn-sm" onClick={navClick(props.onResetAll)}>Сбросить фильтры</a>
                            : props.onRetry !== null && <button type="button" className="btn btn-sm" onClick={props.onRetry}>Повторить</button>}
                    </div>
                )}

                {data === null && props.error === null && <div className="vf-ops-empty" role="status">Загрузка…</div>}

                {data !== null && total === 0 && !props.loading && (props.applied.length > 0 ? (
                    <div className="vf-ops-empty">
                        <div className="vf-ops-empty__title">Сделки не найдены</div>
                        <div className="vf-ops-empty__hint">Измените фильтры или сбросьте их.</div>
                        <a href={props.resetHref} className="btn btn-sm" onClick={navClick(props.onResetAll)}>Сбросить фильтры</a>
                    </div>
                ) : (
                    <div className="vf-ops-empty">
                        <div className="vf-ops-empty__title">Сделок пока нет</div>
                        {props.canWrite && <a href={NEW_DEAL} className="btn btn-primary">Создать сделку</a>}
                    </div>
                ))}

                {items.length > 0 && (
                    <div
                        className={props.loading ? 'table-responsive opacity-50' : 'table-responsive'}
                        aria-busy={props.loading}
                        // Пока грузятся новые строки, прежние недоступны ни мышью, ни с клавиатуры (`inert` нет в типах React 18).
                        ref={(el) => el?.toggleAttribute('inert', props.loading)}
                    >
                        <table className="table card-table table-vcenter vf-ops-table">
                            <thead className="sticky-top">
                                <tr>
                                    <th>Номер</th>
                                    <th>Название</th>
                                    <th className="text-nowrap">Дата признания</th>
                                    <th>Канал</th>
                                    <th>Статус</th>
                                    <th className="text-end">Сумма</th>
                                    <th className="text-end text-nowrap">Прямые расходы</th>
                                    <th className="text-end">Маржа</th>
                                </tr>
                            </thead>
                            <tbody>
                                {items.map((deal) => (
                                    <tr key={deal.id}>
                                        <td className="text-nowrap"><a href={`/deals/${deal.id}`}>{deal.number}</a></td>
                                        <td>{deal.title || '—'}</td>
                                        <td className="text-nowrap">{formatDateRu(deal.recognized_at)}</td>
                                        <td>{optionLabel(channels, deal.channel)}</td>
                                        <td><span className={`badge vf-status ${STATUS_CLASS[deal.status]}`}>{optionLabel(statuses, deal.status)}</span></td>
                                        <td className="text-end text-nowrap"><Amount value={deal.total_amount} /></td>
                                        <td className="text-end text-nowrap"><Amount value={deal.total_direct_cost} /></td>
                                        <td className="text-end text-nowrap"><Amount value={deal.margin} /></td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}

                {data !== null && total > 0 && (
                    <div className="card-footer d-flex align-items-center">
                        <Pagination page={props.page} perPage={data.limit} total={total} hrefFor={props.pageHref} onPage={props.onPage} />
                    </div>
                )}
            </div>
        </>
    );
}

interface OptionPillProps {
    name: string;
    allLabel: string;
    options: readonly Option[];
    value: string;
    onSelect: (id: string) => void;
}

function OptionPill({ name, allLabel, options, value, onSelect }: OptionPillProps): JSX.Element {
    return (
        <FilterPill label={value ? `${name}: ${optionLabel(options, value)}` : name} active={value !== ''} dialogLabel={`Фильтр: ${name.toLowerCase()}`} popClassName="vf-ops-pop--sm">
            {(close) => (
                <ListPicker items={options} selectedId={value} allLabel={allLabel} onSelect={(item) => { close(); onSelect(item?.id ?? ''); }} />
            )}
        </FilterPill>
    );
}
