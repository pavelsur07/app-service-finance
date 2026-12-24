import { toggleBranch } from './branches';
import { useState } from 'react';
import { createPortal } from 'react-dom';
import { CashflowView, ReportFilters } from './CashflowView';
import type { ReportProps } from './CashflowView';
import { reportUrl } from './reportUrl';

interface WidgetProps extends ReportProps {
    toolbar: HTMLElement;
}

export function CashflowWidget({ toolbar, ...props }: WidgetProps): JSX.Element {
    const [expanded, setExpanded] = useState<ReadonlySet<string>>(new Set());
    // Порядок обхода дерева и идентификаторы одинаковы для всех валют.
    const rows = props.tables[0]?.rows ?? [];
    const branches = rows.flatMap(row => row.expandable && row.id ? [row.id] : []);
    const toggle = (id: string): void => setExpanded(current => toggleBranch(rows, current, id));

    return (
        <>
            {createPortal(
                <ReportFilters {...props} href={change => reportUrl(props.query, change)}
                    canExpand={branches.length > 0} allExpanded={branches.length === expanded.size}
                    toggleAll={() => setExpanded(new Set(branches.length === expanded.size ? [] : branches))} />,
                toolbar,
            )}
            <CashflowView {...props} expanded={expanded} toggle={toggle} />
        </>
    );
}
