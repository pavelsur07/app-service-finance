import { AppliedFilters } from '@/react/shared/filters/AppliedFilters';
import type { AppliedFilter } from '@/react/shared/filters/AppliedFilters';
import { FilterPill } from '@/react/shared/filters/FilterPill';
import { ListPicker } from '@/react/shared/filters/ListPicker';
import { currencySymbol, formatDecimal } from '@/react/shared/format/amount';
import { pluralRu } from '@/react/shared/format/plural';
import { navClick } from '@/react/shared/lib/navClick';
import { formatDateRu } from '@/react/shared/period/periodPresets';
import { Pagination } from '@/react/shared/ui/Pagination';
import { FIRST_PAGE, PAYMENT_STATUSES, statusLabel, withFilter } from './address';
import type { DocumentsState } from './address';
import type { InvoicePage, InvoiceTotals } from './documents.types';
import { LoadState, Money, StatusBadges } from './parts';

export interface InvoiceFiltersProps {
    state: DocumentsState;
    onChange: (state: DocumentsState) => void;
}

/** Отбор счетов — в строке фильтров рядом с подключением. */
export function InvoiceFilters({ state, onChange }: InvoiceFiltersProps): JSX.Element {
    return (
        <>
            <FilterPill label={state.status === '' ? 'Оплата' : `Оплата: ${statusLabel(state.status)}`} active={state.status !== ''} dialogLabel="Фильтр по оплате" popClassName="vf-ops-pop--sm">
                {(close) => (
                    <ListPicker
                        items={PAYMENT_STATUSES}
                        selectedId={state.status}
                        allLabel="Все счета"
                        onSelect={(item) => {
                            close();
                            onChange(withFilter(state, { status: PAYMENT_STATUSES.find(({ id }) => id === item?.id)?.id ?? '' }));
                        }}
                    />
                )}
            </FilterPill>
            <button type="button" className={state.cancelled ? 'vf-ops-pill active' : 'vf-ops-pill'} aria-pressed={state.cancelled} onClick={() => onChange(withFilter(state, { cancelled: !state.cancelled }))}>
                Показать отменённые
            </button>
        </>
    );
}

export interface InvoicesViewProps {
    state: DocumentsState;
    hrefFor: (state: DocumentsState) => string;
    /** Новый отбор — на месте. */
    onChange: (state: DocumentsState) => void;
    /** Другая страница или счёт — с начала экрана. */
    onOpen: (state: DocumentsState) => void;
    data: InvoicePage | null;
    loading: boolean;
    error: string | null;
    onRetry: (() => void) | null;
}

/** Реестр счетов: применённые фильтры, итоги по валютам, таблица, страницы. */
export function InvoicesView({ state, hrefFor, onChange, onOpen, data, loading, error, onRetry }: InvoicesViewProps): JSX.Element {
    const items = data?.items ?? [];
    const total = data?.total ?? 0;
    const allRub = items.every((row) => row.currency === 'RUB');
    const chip = (label: string, patch: Partial<DocumentsState>): AppliedFilter => ({
        label, href: hrefFor(withFilter(state, patch)), onRemove: () => onChange(withFilter(state, patch)),
    });
    const applied = [
        ...(state.status === '' ? [] : [chip(`Оплата: ${statusLabel(state.status)}`, { status: '' })]),
        ...(state.cancelled ? [chip('С отменёнными', { cancelled: false })] : []),
    ];

    return (
        <>
            <AppliedFilters items={applied} resetHref={hrefFor(FIRST_PAGE)} onResetAll={() => onChange(FIRST_PAGE)} />

            <div className="vf-ops-bar" role="status" aria-live="polite">
                {data === null ? <>&nbsp;</> : `Найдено ${formatDecimal(String(total), 0)} ${pluralRu(total, ['счёт', 'счёта', 'счетов'])}`}
                {data?.totals.map((line) => <Totals key={line.currency} line={line} />)}
                {data !== null && data.totals.length > 0 && <span className="vf-ops-bar__note">только проведённые, без отменённых</span>}
            </div>

            <LoadState loading={loading} empty={data === null} error={error} onRetry={onRetry} />

            {data !== null && total === 0 && !loading && (applied.length > 0 ? (
                <div className="vf-ops-empty">
                    <div className="vf-ops-empty__title">Счета не найдены</div>
                    <div className="vf-ops-empty__hint">Измените фильтры или сбросьте их.</div>
                    <a href={hrefFor(FIRST_PAGE)} className="btn btn-sm" onClick={navClick(() => onChange(FIRST_PAGE))}>Сбросить фильтры</a>
                </div>
            ) : (
                <div className="vf-ops-empty">
                    <div className="vf-ops-empty__title">Счетов пока нет</div>
                    <div className="vf-ops-empty__hint">Отметьте организации для загрузки в настройках подключения и запустите выгрузку в 1С.</div>
                </div>
            ))}

            {items.length > 0 && (
                <div
                    className={loading ? 'table-responsive opacity-50' : 'table-responsive'}
                    aria-busy={loading}
                    // Пока грузятся новые строки, прежние недоступны ни мышью, ни с клавиатуры (`inert` нет в типах React 18).
                    ref={(el) => el?.toggleAttribute('inert', loading)}
                >
                    <table className="table card-table table-vcenter vf-ops-table">
                        <thead className="sticky-top">
                            <tr>
                                <th>Номер</th>
                                <th>Дата</th>
                                <th>Покупатель</th>
                                <th>Срок оплаты</th>
                                <th className="text-end text-nowrap">{allRub ? 'Сумма, ₽' : 'Сумма'}</th>
                                <th className="text-end text-nowrap">{allRub ? 'Оплачено, ₽' : 'Оплачено'}</th>
                                <th>Статус</th>
                            </tr>
                        </thead>
                        <tbody>
                            {items.map((row) => {
                                const next = { ...state, invoice: { organization: row.organization_id, id: row.id } };
                                const currency = allRub ? null : row.currency;

                                return (
                                    <tr key={`${row.organization_id}:${row.id}`}>
                                        <td><a href={hrefFor(next)} onClick={navClick(() => onOpen(next))}>{row.number ?? 'Без номера'}</a></td>
                                        <td className="vf-ops-date text-nowrap">{formatDateRu(row.date)}</td>
                                        <td>{row.counterparty === null ? <span className="text-secondary">—</span> : <div className="vf-ops-strong vf-ops-clip" title={row.counterparty}>{row.counterparty}</div>}</td>
                                        <td className="text-nowrap">{row.due_date === null ? <span className="text-secondary">—</span> : formatDateRu(row.due_date)}</td>
                                        <td className="text-end text-nowrap">
                                            <Money value={row.amount} currency={currency} />
                                            {row.currency === null && <div className="vf-ops-sub">без валюты</div>}
                                        </td>
                                        <td className="text-end text-nowrap"><Money value={row.paid_amount} currency={currency} /></td>
                                        <td><StatusBadges status={row.status} posted={row.posted} /></td>
                                    </tr>
                                );
                            })}
                        </tbody>
                    </table>
                </div>
            )}

            {data !== null && total > 0 && (
                <div className="card-footer d-flex align-items-center">
                    <Pagination page={state.page} perPage={data.limit} total={total} hrefFor={(page) => hrefFor({ ...state, page })} onPage={(page) => onOpen({ ...state, page })} />
                </div>
            )}
        </>
    );
}

function Totals({ line }: { line: InvoiceTotals }): JSX.Element {
    const sums = [['Выставлено', line.issued], ['Оплачено', line.paid], ['К получению', line.outstanding], ['Просрочено', line.overdue]] as const;

    return (
        <span className="vf-ops-totals">
            {sums.map(([label, value]) => <span key={label} className="vf-ops-total">{label} <Money value={value} currency={line.currency} /></span>)}
            {line.unknown > 0 && (
                <span className="vf-ops-badge-warn">
                    Оплата неизвестна у {line.unknown} {pluralRu(line.unknown, ['счёта', 'счетов', 'счетов'])} ({currencySymbol(line.currency)}), учтены только в выставленной сумме
                </span>
            )}
        </span>
    );
}
