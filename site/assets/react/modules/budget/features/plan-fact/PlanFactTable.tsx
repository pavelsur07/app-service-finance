import { Fragment } from 'react';
import { Amount } from '@/react/shared/ui/Amount';
import type { VisibleRow } from '../budget-grid/grid-logic';
import type { BudgetValueFormat } from '../budget-grid/budget-grid.types';
import {
    deviationDirection,
    formatMetric,
    METRICS,
    METRIC_LABELS,
    periodLabel,
    tableMetrics,
    totalLabel,
} from './plan-fact';
import type { Metric, PlanFactCell, PlanFactPageProps, PlanFactRow } from './plan-fact.types';

interface CellProps {
    metric: Metric;
    cell: PlanFactCell;
    format: BudgetValueFormat;
    link?: string;
}

function CellContent({ metric, cell, format, link }: CellProps): JSX.Element {
    const raw = cell[metric];
    const value =
        format === 'MONEY' && metric !== 'percent' && raw !== null ? (
            <Amount value={raw} decimals={0} signed={metric === 'diff'} />
        ) : (
            formatMetric(cell, format, metric)
        );
    const direction =
        (metric === 'diff' || metric === 'percent') && cell[metric] !== null ? deviationDirection(cell) : null;
    return (
        <>
            {metric === 'fact' && cell.fact !== null && link ? (
                <a href={link} title="Отчёт ОПиУ за месяц">
                    {value}
                </a>
            ) : (
                value
            )}
            {direction !== null && (
                <>
                    <span className={`vf-pf__mark vf-pf__mark--${direction}`} aria-hidden="true">
                        {direction === 'up' ? '▲' : '▼'}
                    </span>
                    <span className="visually-hidden"> {direction === 'up' ? 'лучше плана' : 'хуже плана'}</span>
                </>
            )}
        </>
    );
}

interface TableProps {
    data: PlanFactPageProps;
    rows: VisibleRow<PlanFactRow>[];
    summary: boolean;
    onToggle: (id: string) => void;
}

export function PlanFactTable({ data, rows, summary, onToggle }: TableProps): JSX.Element {
    const { show, layout, period, periodColumns, ytd } = data;
    const all = show === 'all';
    const byRows = all && layout === 'rows';
    const byColumns = all && layout === 'columns';
    const metrics = tableMetrics(show, layout, period);
    const hasTotal = ytd !== null && ytd.months.length > 0;
    const periodWidth = byColumns ? (period === 'quarter' ? 120 : 112) : period === 'quarter' ? 140 : 112;
    const tableWidth =
        260 + periodColumns.length * (byRows ? 1 : metrics.length) * periodWidth + (hasTotal ? 436 : 0) + 118;
    const rowMetrics: (Metric | null)[] = byRows ? ['plan', 'fact', 'diff'] : [null];
    const highlight = (metric: Metric, cell: PlanFactCell): string =>
        cell.significant && metric !== 'plan' ? ' vf-pf__hl' : '';
    return (
        <div
            className={`vf-pf${byRows ? ' vf-pf--rows' : ''}${byColumns ? ' vf-pf--columns' : ''}${summary ? ' vf-pf--summary' : ''}`}
            role="region"
            aria-label="Таблица план–факт"
            tabIndex={0}
        >
            <table className="vf-pf__table" style={{ width: tableWidth }}>
                <colgroup>
                    <col className="u-w-260" />
                    {periodColumns.map((column) =>
                        (byRows ? ['row'] : metrics).map((metric) => (
                            <col
                                key={`${column.key}-${metric}`}
                                className="vf-pf__period"
                                style={{ width: periodWidth }}
                            />
                        )),
                    )}
                    {hasTotal && (
                        <>
                            <col className="vf-pf__mhide u-w-118" />
                            <col className="vf-pf__mhide u-w-118" />
                            <col className="u-w-118" />
                            <col className="u-w-82" />
                        </>
                    )}
                    <col className="vf-pf__mhide u-w-118" />
                </colgroup>
                <thead>
                    <tr>
                        <th rowSpan={2} className="vf-pf__name" scope="col">
                            Статья, ₽
                        </th>
                        {periodColumns.map((column) => (
                            <th
                                key={column.key}
                                className={`vf-pf__period${byColumns ? ' vf-pf__group-start text-center' : ''}`}
                                scope={byColumns ? 'colgroup' : 'col'}
                                colSpan={byColumns ? metrics.length : undefined}
                                rowSpan={byColumns ? undefined : 2}
                            >
                                {periodLabel(column)}
                                {column.state === 'current' && <span className="vf-pf__state"> идёт</span>}
                            </th>
                        ))}
                        {hasTotal && (
                            <th colSpan={4} className="vf-pf__group-start text-center" scope="colgroup">
                                {totalLabel(ytd.months)}
                            </th>
                        )}
                        <th rowSpan={2} className="vf-pf__mhide vf-pf__group-start" scope="col">
                            План года
                        </th>
                    </tr>
                    <tr>
                        {byColumns &&
                            periodColumns.map((column) =>
                                metrics.map((metric, i) => (
                                    <th
                                        key={`${column.key}-${metric}`}
                                        className={`vf-pf__period${i === 0 ? ' vf-pf__group-start' : ''}`}
                                        scope="col"
                                    >
                                        {METRIC_LABELS[metric]}
                                    </th>
                                )),
                            )}
                        {hasTotal &&
                            METRICS.map((metric, i) => (
                                <th
                                    key={metric}
                                    scope="col"
                                    className={`${i < 2 ? 'vf-pf__mhide' : ''}${i === 0 ? ' vf-pf__group-start' : ''}`}
                                >
                                    {METRIC_LABELS[metric]}
                                </th>
                            ))}
                    </tr>
                </thead>
                {rows.map(({ row, hasChildren, collapsed }) => {
                    const rowClass = hasChildren
                        ? 'vf-pf__row--group'
                        : row.type === 'SUBTOTAL'
                          ? 'vf-pf__row--calc'
                          : row.type === 'KPI'
                            ? 'vf-pf__row--kpi'
                            : '';
                    const toggle = (mobile = false): JSX.Element => (
                        <button
                            type="button"
                            className={`vf-pf__chev${mobile ? ' vf-pf__chev--mobile' : ''}`}
                            aria-expanded={!collapsed}
                            aria-label={`${collapsed ? 'Развернуть' : 'Свернуть'} «${row.name}»`}
                            onClick={() => onToggle(row.id)}
                        >
                            <i className="ti ti-chevron-down" aria-hidden="true" />
                        </button>
                    );
                    return (
                        <tbody key={row.id}>
                            {rowMetrics.map((rowMetric, index) => (
                                <tr
                                    key={rowMetric ?? 'single'}
                                    className={`${rowClass}${rowMetric === null ? '' : ` vf-pf__metric vf-pf__metric--${rowMetric}`}`}
                                >
                                    <th scope="row" className="vf-pf__name">
                                        <span className="vf-pf__name-in" style={{ paddingLeft: (row.level - 1) * 20 }}>
                                            {index === 0 ? (
                                                <>
                                                    {hasChildren ? (
                                                        toggle()
                                                    ) : (
                                                        <span className="vf-pf__chev-sp" aria-hidden="true" />
                                                    )}
                                                    <span className="vf-pf__title" title={row.name}>
                                                        {row.name}
                                                    </span>
                                                </>
                                            ) : (
                                                <>
                                                    {rowMetric === 'diff' && hasChildren && toggle(true)}
                                                    <span
                                                        className={`vf-pf__chev-sp${rowMetric === 'diff' && hasChildren ? ' vf-pf__chev-sp--desktop' : ''}`}
                                                        aria-hidden="true"
                                                    />
                                                    {rowMetric === 'diff' && (
                                                        <span className="vf-pf__title vf-pf__title--mobile">
                                                            {row.name}
                                                        </span>
                                                    )}
                                                    <span className="visually-hidden">{row.name}</span>
                                                </>
                                            )}
                                            {rowMetric !== null && (
                                                <span className="vf-pf__tag">{METRIC_LABELS[rowMetric]}</span>
                                            )}
                                        </span>
                                    </th>
                                    {periodColumns.map((column) => (
                                        <Fragment key={column.key}>
                                            {(rowMetric === null ? metrics : [rowMetric]).map((metric, i) => {
                                                const cell = row.cells[column.key];
                                                const link =
                                                    column.kind === 'month' && row.format === 'MONEY'
                                                        ? data.reportLinks[column.key]
                                                        : undefined;
                                                return (
                                                    <td
                                                        key={metric}
                                                        className={`vf-pf__period${byColumns && i === 0 ? ' vf-pf__group-start' : ''}${metric === 'plan' && all ? ' vf-pf__plan' : ''}${highlight(metric, cell)}`}
                                                    >
                                                        <CellContent
                                                            metric={metric}
                                                            cell={cell}
                                                            format={row.format}
                                                            link={link}
                                                        />
                                                    </td>
                                                );
                                            })}
                                        </Fragment>
                                    ))}
                                    {hasTotal &&
                                        METRICS.map((metric, i) => {
                                            const cell = row.cells[ytd.key];
                                            const filled =
                                                rowMetric === null ||
                                                rowMetric === metric ||
                                                (rowMetric === 'diff' && metric === 'percent');
                                            return (
                                                <td
                                                    key={metric}
                                                    className={`${i < 2 ? 'vf-pf__mhide' : ''}${i === 0 ? ' vf-pf__group-start' : ''}${metric === 'plan' ? ' vf-pf__plan' : ''}${filled ? highlight(metric, cell) : ''}`}
                                                >
                                                    {filled && (
                                                        <CellContent metric={metric} cell={cell} format={row.format} />
                                                    )}
                                                </td>
                                            );
                                        })}
                                    <td className="vf-pf__mhide vf-pf__group-start vf-pf__plan">
                                        {(rowMetric === null || rowMetric === 'plan') && (
                                            <CellContent cell={row.cells.total} metric="plan" format={row.format} />
                                        )}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    );
                })}
            </table>
        </div>
    );
}
