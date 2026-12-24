import { ColumnResize } from '@/react/shared/report/ColumnResize';
import { cn } from '@/react/shared/lib/cn';
import { DropdownMenu } from '@/react/shared/ui/DropdownMenu';
import { CheckListPicker } from '@/react/shared/filters/CheckListPicker';
import type { PickerItem } from '@/react/shared/filters/ListPicker';
import { PeriodFilter } from '@/react/shared/period/PeriodFilter';
import { Amount } from '@/react/shared/ui/Amount';
import { isSelectionActive, type ReportQuery } from './reportUrl';

interface Row {
    label: string;
    id?: string | null;
    parent?: string | null;
    level?: number | null;
    expandable?: boolean;
    strong?: boolean;
    cells: { value: string; href: string | null }[];
}

export interface ReportProps {
    query: ReportQuery;
    projects: PickerItem[];
    centers: PickerItem[];
    rubSwitch: boolean;
    resetUrl: string | null;
    periods: string[];
    tables: { currency: string; rows: Row[] }[];
    importUrl: string;
}

interface FiltersProps extends ReportProps {
    href: (change: Partial<ReportQuery>) => string;
}

export function ReportFilters({ query, projects, centers, rubSwitch, resetUrl, href }: FiltersProps): JSX.Element {
    const dimensions = [
        { key: 'projectDirectionIds', label: 'Проекты', items: projects, ids: query.projectDirectionIds },
        { key: 'responsibilityCenterIds', label: 'ЦФО', items: centers, ids: query.responsibilityCenterId ? [query.responsibilityCenterId] : query.responsibilityCenterIds },
    ];

    return (
        <>
            <div className="vf-ops-filterbar__row">
                <PeriodFilter mode="month-range" from={query.from} to={query.to} onChange={(from, to) => window.location.assign(href({ from, to }))} />
                <div className="vf-ops-seg" role="group" aria-label="Группировка">
                    {Object.entries({ month: 'Месяц', quarter: 'Квартал', year: 'Год' }).map(([group, label]) => (
                        <a key={group} href={href({ group })} className={query.group === group ? 'active' : undefined} aria-current={query.group === group}>{label}</a>
                    ))}
                </div>
                {rubSwitch && (
                    <div className="vf-ops-seg" role="group" aria-label="Валюта отчёта">
                        {(['rub', 'currencies'] as const).map(view => (
                            <a key={view} href={href({ view })} className={query.view === view ? 'active' : undefined} aria-current={query.view === view}>
                                {view === 'rub' ? 'В рублях' : 'По валютам'}
                            </a>
                        ))}
                    </div>
                )}
            </div>
            {!query.reconcile && (
                <div className="vf-ops-filterbar__row">
                    {dimensions.map(({ key, label, items, ids }) => {
                        const active = isSelectionActive(ids, items.length) || (key === 'responsibilityCenterIds' && Boolean(query.responsibilityCenterId));

                        const caption = label + ' · ' + (active ? ids?.length ?? 0 : 'Все');

                        return (
                            <DropdownMenu key={key} ariaLabel={caption} buttonClassName={cn('vf-ops-pill', active && 'active')} panelClassName="vf-ops-pop"
                                label={<><span className="vf-ops-pill__label">{caption}</span><i className="ti ti-chevron-down" aria-hidden="true" /></>}>
                                {close => items.length === 0 ? <div className="text-secondary p-3">Нет доступных значений</div> : (
                                    <CheckListPicker selectAll items={items} selectedIds={ids ?? []} onApply={values => {
                                        close();
                                        window.location.assign(href({ [key]: values }));
                                    }} />
                                )}
                            </DropdownMenu>
                        );
                    })}
                    {resetUrl && <a className="btn btn-link" href={resetUrl}>Сбросить фильтры</a>}
                </div>
            )}
        </>
    );
}

interface ViewProps extends ReportProps {
    expanded: ReadonlySet<string>;
    toggle: (id: string) => void;
}

export function CashflowView({ tables, periods, importUrl, expanded, toggle }: ViewProps): JSX.Element {
    if (!tables.length) {
        return (
            <div className="card card-body text-center mb-3">
                <h3>Нет данных за выбранный период</h3>
                <div><a className="btn btn-primary" href={importUrl}>Импорт выписки 1С</a></div>
            </div>
        );
    }

    return (
        <>
            {tables.map(({ currency, rows }) => (
                <section key={currency} className="card mb-4" data-cashflow-currency={currency}>
                    {(tables.length > 1 || currency !== 'RUB') && <div className="card-header"><h2 className="card-title">Движение денежных средств · {currency}</h2></div>}
                    <div className="cf-grid">
                        <table className="table table-vcenter card-table cf-table"
                            onPointerOver={event => {
                                const cell = event.target instanceof Element ? event.target.closest('td, th') : null;
                                if (cell instanceof HTMLTableCellElement && event.pointerType === 'mouse') {
                                    highlightColumn(event.currentTarget, cell.cellIndex);
                                }
                            }}
                            onPointerLeave={event => highlightColumn(event.currentTarget, -1)}
                            aria-label={'ДДС ' + currency}
                            style={{ minWidth: 'calc(var(--cf-col-name) + ' + periods.length + ' * var(--cf-col-period))' }}>
                            <colgroup>
                                <col className="cf-col-name" />
                                {periods.map((_, i) => <col key={i} className="cf-col-period" />)}
                            </colgroup>
                            <thead><tr>
                                <th scope="col">
                                    Статья ДДС{(tables.length > 1 || currency !== 'RUB') && ' · ' + currency}
                                    <ColumnResize label="Статья ДДС" />
                                </th>
                                {periods.map((period, i) => <th key={i} scope="col" className="text-end">{period}</th>)}
                            </tr></thead>
                            <tbody>
                                {rows.map(({ id, parent, label, cells, level, expandable, strong }, index) => {
                                    if (parent && !expanded.has(parent)) return null;

                                    return (
                                        <tr key={id ?? label} className={cn(strong && 'fw-bold', index === rows.length - 1 && 'cf-closing')}>
                                            <td>
                                                <div className="d-flex align-items-center" style={{ paddingLeft: 'calc(var(--vf-space-4) * ' + ((level ?? 1) - 1) + ')' }}>
                                                    {id && expandable ? (
                                                        <button type="button" className="cf-toggle border-0 bg-transparent p-0 text-reset" aria-label={label}
                                                            aria-expanded={expanded.has(id)} onClick={() => toggle(id)}>
                                                            <span aria-hidden="true">{expanded.has(id) ? '▾' : '▸'}</span>
                                                        </button>
                                                    ) : id && <span className="cf-toggle-spacer" />}
                                                    <span className="text-truncate" title={label}>{label}</span>
                                                </div>
                                            </td>
                                            {!cells.length && periods.map((_, i) => <td key={i} />)}
                                            {cells.map(({ value, href }, i) => {
                                                const amount = <Amount value={value} income={!value.startsWith('-')} />;

                                                return (
                                                    <td key={i} className="text-end">
                                                        {href ? <DrillLink href={href}>{amount}</DrillLink> : amount}
                                                    </td>
                                                );
                                            })}
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    </div>
                </section>
            ))}
        </>
    );
}

// Фон col проходит через прозрачные ячейки. Движение мыши не перерисовывает дерево React.
function highlightColumn(table: HTMLTableElement, index: number): void {
    const current = table.querySelector('.cf-highlight');
    const next = index > 0 ? table.querySelector('colgroup')?.children[index] : null;
    if (current === next) return;
    current?.classList.remove('cf-highlight');
    next?.classList.add('cf-highlight');
}

interface DrillProps {
    href: string;
    children: JSX.Element;
}

/** Мышью сумму можно выделить. Касание, клавиатура и модификаторы работают как у обычной ссылки. */
function DrillLink({ href, children }: DrillProps): JSX.Element {
    return (
        <a href={href} className="cf-drill-link d-block" title="Двойной клик — операции"
            onClick={event => {
                const native = event.nativeEvent;
                if (event.detail > 0 && !event.ctrlKey && !event.metaKey && !event.shiftKey && !event.altKey
                    && !('pointerType' in native && native.pointerType === 'touch')) {
                    event.preventDefault();
                }
            }}
            onDoubleClick={event => {
                if (!event.ctrlKey && !event.metaKey && !event.shiftKey && !event.altKey) window.location.assign(href);
            }}>
            {children}
        </a>
    );
}
