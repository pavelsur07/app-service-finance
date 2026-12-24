import type { ReactNode } from 'react';
import { ReportArticle, ReportTable } from '@/react/shared/report/ReportTable';
import { resultClass } from '@/react/shared/report/results';
import { cn } from '@/react/shared/lib/cn';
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
import type { Metric, PlanFactCell, PlanFactColumn, PlanFactPageProps, PlanFactRow } from './plan-fact.types';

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
                <a className="cf-drill-link" href={link} title="Отчёт ОПиУ за месяц">
                    {value}
                </a>
            ) : (
                value
            )}
            {direction !== null && (
                <>
                    <span className="budget-mark" aria-hidden="true">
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
    /** Узкий экран: только отклонение и процент итога. */
    brief: boolean;
    onToggle: (id: string) => void;
}

/** Группа столбцов под одним заголовком: период, итог закрытых месяцев или план года. */
interface Group {
    key: string;
    label: ReactNode;
    /** null — показатель задаёт строка («Строками»). */
    metrics: (Metric | null)[];
    /** Есть вторая строка шапки с показателями. */
    split: boolean;
    link?: string;
}

const periodHeader = (column: PlanFactColumn): ReactNode => (
    <>{periodLabel(column)}{column.state === 'current' && <span className="fw-normal text-lowercase"> идёт</span>}</>
);

function columnGroups(data: PlanFactPageProps, brief: boolean): Group[] {
    const { show, layout, period, ytd } = data;
    const byRows = show === 'all' && layout === 'rows';
    const byColumns = show === 'all' && layout === 'columns';
    const groups: Group[] = brief ? [] : data.periodColumns.map((column) => ({
        key: column.key,
        label: periodHeader(column),
        metrics: byRows ? [null] : tableMetrics(show, layout, period),
        split: byColumns,
        link: column.kind === 'month' ? data.reportLinks[column.key] : undefined,
    }));
    if (ytd !== null && ytd.months.length > 0) {
        groups.push({ key: ytd.key, label: totalLabel(ytd.months), metrics: brief ? ['diff', 'percent'] : METRICS, split: true });
    }
    if (!brief) {
        groups.push({ key: 'total', label: 'План года', metrics: ['plan'], split: false });
    }

    return groups;
}

export function PlanFactTable({ data, rows, brief, onToggle }: TableProps): JSX.Element {
    const all = data.show === 'all';
    const byRows = all && data.layout === 'rows';
    const groups = columnGroups(data, brief);
    const twoRows = groups.some((group) => group.split);
    const lines: (Metric | null)[] = !byRows ? [null] : brief ? ['diff'] : ['plan', 'fact', 'diff'];
    const start = (group: Group, index: number): string | false => index === 0 && (group.split || group.key === 'total') && 'budget-group';

    return (
        <ReportTable
            label="План–факт"
            article="Статья, ₽"
            className="budget-table budget-plan-fact"
            columnCount={groups.reduce((count, group) => count + group.metrics.length, 0)}
            headers={groups.map((group) => (
                <th
                    key={group.key}
                    scope={group.split ? 'colgroup' : 'col'}
                    colSpan={group.metrics.length}
                    rowSpan={twoRows && !group.split ? 2 : undefined}
                    className={cn(group.split ? 'text-center' : 'text-end', start(group, 0))}
                >
                    {group.label}
                </th>
            ))}
            subheaders={twoRows && groups.filter((group) => group.split).flatMap((group) => group.metrics.map((metric, index) => (
                <th key={`${group.key}-${metric}`} scope="col" className={cn('text-end', start(group, index))}>
                    {metric !== null && METRIC_LABELS[metric]}
                </th>
            )))}
        >
            {rows.flatMap(({ row, hasChildren, collapsed }) => lines.map((line, lineIndex) => (
                <tr
                    key={`${row.id}-${line ?? 'single'}`}
                    className={cn(
                        (hasChildren || row.type === 'SUBTOTAL') && 'fw-bold',
                        row.type === 'KPI' && 'budget-kpi',
                        resultClass(row, lines.length === 1),
                        lineIndex > 0 && 'budget-line',
                    )}
                >
                    {lineIndex === 0 ? (
                        <ReportArticle
                            name={row.name}
                            level={row.level}
                            expanded={!collapsed}
                            onToggle={hasChildren ? () => onToggle(row.id) : undefined}
                            note={line === null || brief ? undefined : METRIC_LABELS[line]}
                        />
                    ) : (
                        <td role="rowheader">
                            <div className="d-flex">
                                <span className="visually-hidden">{row.name}</span>
                                <span className="report-note">{line !== null && METRIC_LABELS[line]}</span>
                            </div>
                        </td>
                    )}
                    {groups.flatMap((group) => group.metrics.map((column, index) => {
                        const metric = column ?? line ?? 'plan';
                        const cell = row.cells[group.key];
                        // «Строками» итог заполнен по диагонали: у строки свой показатель, процент — в строке отклонения.
                        const filled = line === null || column === null || column === line || (line === 'diff' && column === 'percent');

                        return (
                            <td
                                key={`${group.key}-${index}`}
                                className={cn(
                                    'text-end',
                                    start(group, index),
                                    metric === 'plan' && (all || group.key === 'total' || group.key === data.ytd?.key) && 'budget-plan',
                                    filled && cell.significant && metric !== 'plan' && group.key !== 'total' && 'budget-highlight',
                                )}
                            >
                                {filled && <CellContent metric={metric} cell={cell} format={row.format} link={row.format === 'MONEY' ? group.link : undefined} />}
                            </td>
                        );
                    }))}
                </tr>
            )))}
        </ReportTable>
    );
}
