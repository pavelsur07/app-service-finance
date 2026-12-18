import type { CSSProperties, MouseEvent } from 'react';
import { cn } from '@/react/shared/lib/cn';
import { Amount } from '@/react/shared/ui/Amount';
import { type Cell, journalHref, parseCell } from './cell';
import type { PlReport, PlReportRow } from './pl-report.types';
import { toggleRow, visibleRows } from './tree';
import { useTableScroll } from './useTableScroll';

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

/** Дерево статей ОПиУ: открывается свёрнутым до корневых, раскрытое сохраняется при смене фильтров. */
export function PlReportTable({ report, showMeta, expanded, onExpandedChange, journalUrl }: PlReportTableProps): JSX.Element {
    const { columns, rows } = report;
    const { frameRef, scrollRef } = useTableScroll();
    const dataColumn = report.filters.layout === 'projects' ? 'pl-col-project' : 'pl-col-period';
    // table-layout: fixed — без min-width по числу колонок таблица сожмётся вместо прокрутки.
    const widths = [
        'pl-col-name',
        ...(showMeta ? ['pl-col-meta-code', 'pl-col-meta-type'] : []),
        ...columns.map((column) => column.id === TOTAL ? 'pl-col-total' : dataColumn),
    ];
    const style = {
        '--pl-col-period': report.filters.grouping === 'week' ? '220px' : '160px',
        minWidth: `calc(${widths.map((name) => `var(--${name})`).join(' + ')})`,
    } as CSSProperties;

    const onToggle = (event: MouseEvent<HTMLButtonElement>, id: string): void => {
        // Выделение текста названия — не клик по переключателю.
        const selection = window.getSelection();
        if (selection !== null && !selection.isCollapsed && selection.anchorNode !== null && event.currentTarget.contains(selection.anchorNode)) {
            return;
        }
        onExpandedChange(toggleRow(rows, expanded, id));
    };

    return (
        <div ref={frameRef} className={cn('pl-scroll-frame', columns.some((column) => column.id === TOTAL) && 'has-total')}>
            {/* tabIndex: таблицу листают стрелками, PageUp/PageDown, Home/End. */}
            <div ref={scrollRef} className="card table-responsive pl-scroll" tabIndex={0} role="region" aria-label="Таблица отчёта, прокручивается">
                {/* Согласован бухгалтерский формат: отрицательные — в скобках вместо U+2212. */}
                <table className="table table-vcenter pl-table" style={style}>
                    <colgroup>{widths.map((name, index) => <col key={index} className={name} />)}</colgroup>
                    <thead>
                        <tr>
                            <th>Строка</th>
                            {showMeta && <><th>Код</th><th>Тип</th></>}
                            {columns.map((column) => (
                                <th key={column.id} className={cn('text-end', column.id === TOTAL && 'pl-cell-total')} title={column.label + (column.is_shared ? ' (Shared)' : '')}>
                                    {column.label}{column.is_shared && <> <span className="text-muted">(Shared)</span></>}
                                </th>
                            ))}
                        </tr>
                    </thead>
                    <tbody>
                        {visibleRows(rows, expanded).map(({ row, hasChildren }) => (
                            <tr key={row.id} className={cn('pl-row', hasChildren && 'fw-bold')}>
                                <td style={{ paddingLeft: `${(row.level - 1) * 20}px` }}>
                                    {hasChildren
                                        ? <button className="pl-name pl-toggle" type="button" aria-expanded={expanded.has(row.id)} title={row.name} onClick={(event) => onToggle(event, row.id)}>{row.name}</button>
                                        : <span className="pl-name" title={row.name}>{row.name}</span>}
                                </td>
                                {showMeta && <><td><code>{row.code ?? '—'}</code></td><td>{row.type}</td></>}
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
                        ))}
                        {rows.length === 0 && <tr><td colSpan={widths.length} className="text-muted">Нет строк отчёта</td></tr>}
                    </tbody>
                </table>
            </div>
        </div>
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
