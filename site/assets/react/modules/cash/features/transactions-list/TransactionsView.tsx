import { AppliedFilters } from '@/react/shared/filters/AppliedFilters';
import type { AppliedFilter } from '@/react/shared/filters/AppliedFilters';
import { SortLink } from '@/react/shared/ui/SortLink';
import { ariaSort, nextSort } from '@/react/shared/ui/sort';
import { Amount } from '@/react/shared/ui/Amount';
import { currencySymbol, formatDecimal } from '@/react/shared/format/amount';
import { pluralRu } from '@/react/shared/format/plural';
import { navClick } from '@/react/shared/lib/navClick';
import { DropdownMenu } from '@/react/shared/ui/DropdownMenu';
import { IndeterminateCheckbox } from '@/react/shared/ui/IndeterminateCheckbox';
import { Pagination } from '@/react/shared/ui/Pagination';
import { AssignmentControls } from './AssignmentControls';
import type { SelectionProps } from './AssignmentControls';
import { target } from './assignment';
import { FilterBar } from './FilterBar';
import type { FilterBarProps } from './FilterBar';
import { TransactionRow } from './TransactionRow';
import { ROUTES, TABS } from './transactions.api';
import type { Notice, TransactionPage, TransactionRow as Row } from './transactions.types';

export type RowAction = 'accept' | 'dismiss' | 'autoRule' | 'createFrom' | 'delete';

export interface TransactionsViewProps {
    assignment: SelectionProps;
    canWrite: boolean;
    reviewOverdueLabel: string | null;
    notice: Notice | null;
    onNoticeClose: () => void;
    /** Текущие фильтры без страницы (`?…`) — для экспорта и «Добавить». */
    search: string;
    /** Адрес списка с номером страницы — для «Редактировать» (возврат на ту же страницу). */
    rowSearch: string;
    filterBar: FilterBarProps;
    applied: AppliedFilter[];
    resetHref: string;
    onResetAll: () => void;
    hasFilters: boolean;
    data: TransactionPage | null;
    loading: boolean;
    error: string | null;
    invalidFilters: boolean;
    onRetry: () => void;
    page: number;
    pageHref: (page: number) => string;
    onPage: (page: number) => void;
    selected: ReadonlySet<string>;
    onSelect: (id: string, selected: boolean) => void;
    onSelectAll: (selected: boolean) => void;
    onBulkDelete: () => void;
    /** Строки с запросом в полёте — их кнопки выключены. */
    busyIds: ReadonlySet<string>;
    onRowAction: (action: RowAction, row: Row) => void;
}

/** Экран «Операции ДДС» (бывшая Twig-разметка страницы), только пропсы. */
export function TransactionsView(props: TransactionsViewProps): JSX.Element {
    const { data, selected } = props;
    const items = data?.items ?? [];
    const total = data?.total ?? 0;
    const selectable = items.filter((r) => r.transfer_id === null);
    const allSelected = selectable.length > 0 && selectable.every((r) => selected.has(r.id));
    const someSelected = selected.size > 0 && !allSelected;
    const { filters, onChange, hrefFor } = props.filterBar;
    const current = { sort: filters.sort ?? 'date', dir: filters.dir === 'asc' ? 'asc' as const : 'desc' as const };
    const sortLink = (column: 'date' | 'amount', label: string): JSX.Element => {
        const next = { ...filters, ...nextSort(current, column) };

        return <SortLink active={current.sort === column} dir={current.dir} href={hrefFor(next)} onSort={() => onChange(next)}>{label}</SortLink>;
    };
    const allRub = items.every((r) => r.currency === 'RUB');

    return (
        <>
            <div className="vf-ops-head">
                <div className="vf-ops-head__title">
                    <nav aria-label="Путь">
                        <ol className="breadcrumb">
                            <li className="breadcrumb-item">Деньги</li>
                            <li className="breadcrumb-item active" aria-current="page">Операции ДДС</li>
                        </ol>
                    </nav>
                    <h1>Операции ДДС</h1>
                    <p className="vf-ops-head__lead">Все движения денег по счетам и кассам: загружайте выписки, разносите операции по статьям и формируйте ОПиУ.</p>
                </div>
                <div className="btn-list d-print-none">
                    {props.canWrite && <a href={`${ROUTES.assign}${props.search}`} className="btn">Разнести</a>}
                    {props.canWrite && <a href={ROUTES.mcpDrafts} className="btn">Черновики MCP</a>}
                    <a href={`${ROUTES.export}${props.search}`} className="btn" data-testid="btn-export-xls">
                        <i className="ti ti-download me-1" aria-hidden="true" />
                        Экспорт XLS
                    </a>
                    <DropdownMenu label={<><i className="ti ti-upload me-1" aria-hidden="true" />Импорт</>} buttonClassName="btn dropdown-toggle">
                        {() => (
                            <>
                                <a className="dropdown-item" role="menuitem" href={ROUTES.import1c} data-testid="btn-import-1c">Импорт 1С</a>
                                <a className="dropdown-item" role="menuitem" href={ROUTES.importFile} data-testid="btn-import-file">Импорт из файла</a>
                            </>
                        )}
                    </DropdownMenu>
                    <DropdownMenu label={<><i className="ti ti-plus me-1" aria-hidden="true" />Добавить</>} buttonClassName="btn btn-primary dropdown-toggle">
                        {() => (
                            <>
                                <a className="dropdown-item" role="menuitem" href={`${ROUTES.newTransaction}${props.search}`}>Операция</a>
                                <a className="dropdown-item" role="menuitem" href={ROUTES.newTransfer}>Перевод между счетами</a>
                            </>
                        )}
                    </DropdownMenu>
                </div>
            </div>

            {props.reviewOverdueLabel !== null && (
                <div className="alert alert-warning d-flex align-items-center justify-content-between gap-2 vf-review-banner" role="status">
                    <span>Проверьте статьи ДДС за {props.reviewOverdueLabel}</span>
                    <a href={ROUTES.review} className="btn btn-sm">Перейти к проверке</a>
                </div>
            )}

            {props.notice !== null && (
                <div className={`alert alert-${props.notice.variant} alert-dismissible mb-3`} role={props.notice.variant === 'danger' ? 'alert' : 'status'}>
                    <span>{props.notice.text}</span>
                    {props.canWrite && props.notice.undo && <button type="button" className="btn btn-link vf-ops-undo" onClick={props.notice.undo}>Отменить</button>}
                    <button type="button" className="btn-close" aria-label="Закрыть" onClick={props.onNoticeClose} />
                </div>
            )}

            <div className="card cashflow-ops vf-ops mb-4">
                <div className="card-header">
                    <ul className="nav nav-tabs card-header-tabs">
                        {TABS.map((tab) => (
                            <li key={tab.label} className="nav-item">
                                <a className={tab.active ? 'nav-link active' : 'nav-link'} href={tab.href} aria-current={tab.active ? 'page' : undefined}>{tab.label}</a>
                            </li>
                        ))}
                    </ul>
                </div>

                <FilterBar {...props.filterBar} />
                <AppliedFilters items={props.applied} resetHref={props.resetHref} onResetAll={props.onResetAll} />

                {selected.size > 0 ? (
                    <div className="vf-ops-bar vf-ops-bar--selection" role="toolbar" aria-label="Действия с выбранными">
                        <span className="vf-ops-bar__count">Выбрано: {selected.size}</span>
                        <AssignmentControls {...props.assignment} />
                        <button type="button" className="btn btn-sm vf-btn-destructive" disabled={props.assignment.busy || (props.assignment.allFound && props.assignment.targets.every((item) => item.split))} onClick={props.onBulkDelete}>
                            <i className="ti ti-trash me-1" aria-hidden="true" />
                            Удалить
                        </button>
                        <button type="button" className="btn btn-link" disabled={props.assignment.busy} onClick={() => props.onSelectAll(false)}>Снять выбор</button>
                    </div>
                ) : (
                    <div className="vf-ops-bar" role="status" aria-live="polite">
                        {data === null ? ' ' : `Найдено ${formatDecimal(String(total), 0)} ${pluralRu(total, ['операция', 'операции', 'операций'])}`}
                        {data?.totals.map((line) => (
                            <span className="vf-ops-totals" key={line.currency}>
                                <span className="vf-ops-total">Приток <Amount value={line.inflow} income signed currency={currencySymbol(line.currency)} /></span>
                                <span className="vf-ops-total">Отток <Amount value={line.outflow} signed negate currency={currencySymbol(line.currency)} /></span>
                                <span className="vf-ops-total">Разница <Amount value={line.net} signed currency={currencySymbol(line.currency)} /></span>
                            </span>
                        ))}
                        {data && data.totals.length > 0 && <span className="vf-ops-bar__note">без переводов</span>}
                    </div>
                )}

                {props.error !== null && (
                    <div className="alert alert-danger m-3 d-flex align-items-center justify-content-between gap-2" role="alert">
                        <span>{props.error}</span>
                        {props.invalidFilters
                            ? <a href={props.resetHref} className="btn btn-sm" onClick={navClick(props.onResetAll)}>Сбросить фильтры</a>
                            : <button type="button" className="btn btn-sm" onClick={props.onRetry}>Повторить</button>}
                    </div>
                )}

                {data === null && props.error === null && <div className="vf-ops-empty" role="status">Загрузка…</div>}

                {data !== null && total === 0 && !props.loading && (filters.onlyUnallocated === '1' ? (
                    <div className="vf-ops-empty">
                        <div className="vf-ops-empty__title">Нераспределённых операций нет</div>
                        <button type="button" className="btn btn-sm" onClick={() => onChange({ ...filters, onlyUnallocated: '' })}>Показать все операции</button>
                    </div>
                ) : props.hasFilters ? (
                    <div className="vf-ops-empty">
                        <div className="vf-ops-empty__title">Операции не найдены</div>
                        <div className="vf-ops-empty__hint">Измените фильтры или сбросьте их.</div>
                        <a href={props.resetHref} className="btn btn-sm" onClick={navClick(props.onResetAll)}>Сбросить фильтры</a>
                    </div>
                ) : (
                    <div className="vf-ops-empty">
                        <div className="vf-ops-empty__title">Пока нет операций</div>
                        <div className="vf-ops-empty__hint">Загрузите выписку в формате 1С или добавьте операцию вручную.</div>
                        <div className="btn-list justify-content-center">
                            <a href={ROUTES.import1c} className="btn btn-primary">Импорт 1С</a>
                            <a href={ROUTES.importFile} className="btn" data-testid="btn-import-file-empty">Импорт из файла</a>
                            <a href={`${ROUTES.newTransaction}${props.search}`} className="btn">Добавить операцию</a>
                        </div>
                    </div>
                ))}

                {items.length > 0 && (
                    <div
                        className={props.loading ? 'table-responsive opacity-50' : 'table-responsive'}
                        aria-busy={props.loading}
                        // Пока грузятся новые строки, прежние недоступны ни мышью, ни с клавиатуры (`inert` нет в типах React 18).
                        ref={(el) => el?.toggleAttribute('inert', props.loading || props.assignment.busy)}
                    >
                        <table className="table card-table table-vcenter vf-ops-table">
                            <thead className="sticky-top">
                                <tr>
                                    {props.canWrite && <th className="w-1">
                                        <IndeterminateCheckbox
                                            indeterminate={someSelected}
                                            className="form-check-input m-0"
                                            aria-label="Выбрать все транзакции на странице"
                                            checked={allSelected}
                                            disabled={selectable.length === 0 || props.loading}
                                            onChange={(e) => props.onSelectAll(e.target.checked)}
                                        />
                                    </th>}
                                    <th aria-sort={ariaSort(current, 'date')}>{sortLink('date', 'Дата / счёт')}</th>
                                    <th className="text-end text-nowrap" aria-sort={ariaSort(current, 'amount')}>{sortLink('amount', allRub ? 'Сумма, ₽' : 'Сумма')}</th>
                                    <th>Статья / проект</th>
                                    <th>Контрагент</th>
                                    <th className="text-center text-nowrap" title="Зелёная — документы ОПиУ созданы, серая — можно создать, жёлтая — создан без полного маппинга">ОПиУ</th>
                                    <th><span className="visually-hidden">Действия</span></th>
                                </tr>
                            </thead>
                            <tbody>
                                {items.map((row) => (
                                    <TransactionRow
                                        key={row.id}
                                        row={row}
                                        tree={props.assignment.tree}
                                        chooseCategory={(id) => props.assignment.chooseCategory(id, [target(row)])}
                                        allRub={allRub}
                                        selected={selected.has(row.id)}
                                        canWrite={props.canWrite}
                                        search={props.rowSearch}
                                        busy={props.busyIds.has(row.id)}
                                        onSelect={(checked) => props.onSelect(row.id, checked)}
                                        onAccept={() => props.onRowAction('accept', row)}
                                        onDismiss={() => props.onRowAction('dismiss', row)}
                                        onAutoRule={() => props.onRowAction('autoRule', row)}
                                        onCreateFrom={() => props.onRowAction('createFrom', row)}
                                        onDelete={() => props.onRowAction('delete', row)}
                                    />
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
