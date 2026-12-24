import type { ReactNode } from 'react';
import { cn } from '@/react/shared/lib/cn';
import { ColumnResize } from './ColumnResize';
import { columnHover } from './highlightColumn';

interface Props {
    label: string;
    article: string;
    className: string;
    columnCount: number;
    headers: ReactNode;
    /** Вторая строка шапки; ячейки первой, под которыми её нет, занимают обе. */
    subheaders?: ReactNode;
    children: ReactNode;
}

/** Колонки расширяются под суммы. Рамка остаётся в видимой области общей прокрутки. */
export function ReportTable({ label, article, className, columnCount, headers, subheaders, children }: Props): JSX.Element {
    return (
        <div className="report-grid">
            <table {...columnHover} aria-label={label} className={cn('table table-vcenter card-table report-table', className)}>
                <colgroup>
                    <col className="report-article" />
                    {Array.from({ length: columnCount }, (_, index) => <col key={index} />)}
                </colgroup>
                <thead>
                    <tr>
                        <th scope="col" rowSpan={subheaders ? 2 : undefined}>{article}<ColumnResize label={article} /></th>
                        {headers}
                    </tr>
                    {subheaders && <tr>{subheaders}</tr>}
                </thead>
                <tbody>{children}</tbody>
            </table>
        </div>
    );
}

interface ArticleProps {
    name: string;
    level: number;
    expanded?: boolean;
    onToggle?: () => void;
    indent?: boolean;
    /** Пояснение справа от названия; сокращается раньше него. */
    note?: ReactNode;
}

export function ReportArticle({ name, level, expanded, onToggle, indent = true, note }: ArticleProps): JSX.Element {
    const label = <span className="text-truncate" title={name}>{name}</span>;

    return (
        <td role="rowheader">
            <div className="d-flex align-items-center" style={{ paddingLeft: `calc(var(--vf-space-4) * ${level - 1})` }}>
                {onToggle ? (
                    <button className="report-toggle" type="button" aria-expanded={expanded} onClick={event => {
                        const selection = window.getSelection();
                        if (selection && !selection.isCollapsed && event.currentTarget.contains(selection.anchorNode)) return;
                        onToggle();
                    }}>
                        <span className="report-marker" aria-hidden="true">{expanded ? '▾' : '▸'}</span>
                        {label}
                    </button>
                ) : <>{indent && <span className="report-marker" />}{label}</>}
                {note && <span className="report-note text-truncate">{note}</span>}
            </div>
        </td>
    );
}
