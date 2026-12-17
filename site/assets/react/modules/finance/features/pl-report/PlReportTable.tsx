import type { CSSProperties, MouseEvent } from 'react';
import { cn } from '@/react/shared/lib/cn';
import { Amount } from '@/react/shared/ui/Amount';
import { parseCell } from './cell';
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
}

const TOTAL = '_total';

/** Дерево статей ОПиУ: открывается свёрнутым до корневых, раскрытое сохраняется при смене фильтров. */
export function PlReportTable({ report, showMeta, expanded, onExpandedChange }: PlReportTableProps): JSX.Element {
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
                                {columns.map((column) => (
                                    <ValueCell key={column.id} raw={row.values[column.id]} format={row.format} className={cn('text-end', column.id === TOTAL && 'fw-bold pl-cell-total')} />
                                ))}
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
    raw: string | undefined;
    format: PlReportRow['format'];
    className: string;
}

function ValueCell({ raw, format, className }: ValueCellProps): JSX.Element {
    const cell = parseCell(raw, format);
    if (cell === null) {
        return <td className={className} title="—">—</td>;
    }

    return (
        <td className={className} title={cell.text}>
            {format === 'MONEY' ? <>{cell.negative && '('}<Amount value={cell.abs} />{cell.negative && ')'}</> : cell.text}
        </td>
    );
}
