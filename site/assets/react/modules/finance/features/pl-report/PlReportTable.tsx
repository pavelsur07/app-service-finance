import { cn } from '@/react/shared/lib/cn';
import { Amount } from '@/react/shared/ui/Amount';
import { type Cell, journalHref, parseCell } from './cell';
import type { PlReport, PlReportRow } from './pl-report.types';
import { toggleRow, visibleRows } from './tree';
import { ReportArticle, ReportTable } from '@/react/shared/report/ReportTable';

export interface PlReportTableProps {
    report: PlReport;
    /** Колонки «Код» и «Тип». */
    showMeta: boolean;
    /** Раскрытые статьи. */
    expanded: ReadonlySet<string>;
    onExpandedChange: (expanded: ReadonlySet<string>) => void;
    /** Журнал операций ОПиУ: сумма ячейки — ссылка на операции, из которых она сложилась. */
    journalUrl: string;
}

const TOTAL = '_total';
// Коды из шаблонов ОПиУ. CM4 — операционная прибыль в шаблоне маркетплейса.
const RESULTS = new Set(['GROSS_PROFIT', 'EBITDA', 'CM4', 'NET_PROFIT']);

/** Дерево статей ОПиУ: открывается свёрнутым до корневых, раскрытое сохраняется при смене фильтров. */
export function PlReportTable({ report, showMeta, expanded, onExpandedChange, journalUrl }: PlReportTableProps): JSX.Element {
    const { columns, rows } = report;
    const count = columns.length + (showMeta ? 2 : 0);
    const projects = report.filters.layout === 'projects';
    const headers = (
        <>
            {showMeta && <><th scope="col" className="pl-meta">Код</th><th scope="col" className="pl-meta">Тип</th></>}
            {columns.map(column => {
                const label = column.label + (column.is_shared ? ' (Shared)' : '');

                return (
                    <th scope="col" key={column.id} data-report-total={column.id === TOTAL ? true : undefined}
                        className={cn('text-end', column.id === TOTAL && 'pl-cell-total')} title={label}>
                        <span className="pl-heading">{column.label}{column.is_shared && <span className="text-muted"> (Shared)</span>}</span>
                    </th>
                );
            })}
        </>
    );

    return (
        <ReportTable label="ОПиУ" article="Статья ОПиУ" headers={headers} columnCount={count}
            className={cn('pl-table', projects ? 'pl-projects' : report.filters.grouping === 'week' && 'pl-week')}>
            {visibleRows(rows, expanded).map(({ row, hasChildren }) => {
                const result = row.level === 1 && row.code !== null && RESULTS.has(row.code);

                return (
                    <tr key={row.id} className={cn((hasChildren || result) && 'fw-bold', result && 'pl-result',
                        result && row.code === 'NET_PROFIT' && 'report-closing')}>
                        <ReportArticle name={row.name} level={row.level} expanded={expanded.has(row.id)}
                            onToggle={hasChildren ? () => onExpandedChange(toggleRow(rows, expanded, row.id)) : undefined} />
                        {showMeta && <><td className="pl-meta"><code>{row.code ?? '—'}</code></td><td className="pl-meta">{row.type}</td></>}
                        {columns.map((column) => {
                            const cell = parseCell(row.values[column.id], row.format);

                            return (
                                <ValueCell
                                    key={column.id}
                                    cell={cell}
                                    format={row.format}
                                    href={journalHref(journalUrl, row, column, cell)}
                                    label={`Операции: ${row.name}, ${column.label}`}
                                    className={cn('text-end', column.id === TOTAL && 'fw-bold pl-cell-total')}
                                />
                            );
                        })}
                    </tr>
                );
            })}
            {rows.length === 0 && <tr><td colSpan={count + 1} className="text-muted">Нет строк отчёта</td></tr>}
        </ReportTable>
    );
}

interface ValueCellProps {
    cell: Cell | null;
    format: PlReportRow['format'];
    href: string | null;
    /** Для экранного диктора: текст ссылки — одна сумма. */
    label: string;
    className: string;
}

function ValueCell({ cell, format, href, label, className }: ValueCellProps): JSX.Element {
    if (cell === null) {
        return <td className={className} title="—">—</td>;
    }
    const value = format === 'MONEY' ? <>{cell.negative && '('}<Amount value={cell.abs} />{cell.negative && ')'}</> : cell.text;

    return (
        <td className={className} title={href === null ? cell.text : `${cell.text} — открыть операции`}>
            {href === null ? value : <a className="pl-cell-link" href={href} aria-label={`${label}: ${cell.text}`}>{value}</a>}
        </td>
    );
}
